<?php

namespace App\Services;

use App\Models\Chat;
use App\Models\ChatGroupMember;
use App\Models\ChatGroupMessage;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;

final class MobileNotificationService
{
    public const CATEGORIES = ['chat', 'task', 'submission', 'verification', 'attendance', 'reminder', 'announcement', 'material', 'achievement'];
    public const ROUTES = ['/notifications', '/chat', '/tasks', '/attendance', '/announcements', '/materials', '/achievements'];
    public const INBOX = 'mobile_notifications';
    public const PREFS = 'mobile_notification_preferences';
    public const QUEUE = 'mobile_notification_deliveries';

    public function ready(): bool
    {
        return config('fcm.inbox') && Schema::hasTable(self::INBOX) && Schema::hasTable(self::PREFS)
            && Schema::hasTable(self::QUEUE) && Schema::hasColumn('mobile_device_tokens', 'access_token_id');
    }

    public function preferences(MobileAccount $account): array
    {
        $json = DB::table(self::PREFS)->where($account->scope())->value('settings');
        return array_replace_recursive([
            'push_enabled' => true, 'hide_preview' => true,
            'direct_push' => true, 'group_push' => true, 'muted_threads' => [],
            'categories' => array_fill_keys(self::CATEGORIES, true),
            'quiet_start' => null, 'quiet_end' => null,
        ], json_decode($json ?? '{}', true, flags: JSON_THROW_ON_ERROR));
    }

    public function allowed(array $prefs, string $category, ?string $thread = null): bool
    {
        if (!$prefs['push_enabled'] || !($prefs['categories'][$category] ?? false)) return false;
        if ($category !== 'chat') return true;
        $toggle = str_starts_with($thread ?? '', 'group:') ? 'group_push' : 'direct_push';
        return ($prefs[$toggle] ?? true) && !in_array($thread, $prefs['muted_threads'] ?? [], true);
    }

    public function enqueue(string $role, int $id, string $eventKey, string $category, string $title, string $body, string $route = '/notifications'): void
    {
        $this->enqueueMany([[$role, $id]], $eventKey, $category, $title, $body, $route);
    }

    /** @param iterable<array{0:string,1:int}> $accounts */
    public function enqueueMany(iterable $accounts, string $eventKey, string $category, string $title, string $body, string $route = '/notifications', ?int $groupId = null, ?string $thread = null): void
    {
        if (! in_array($category, self::CATEGORIES, true) || ! in_array($route, self::ROUTES, true)
            || trim($eventKey) === '' || trim($title) === '' || mb_strlen($title) > 120 || mb_strlen($body) > 500) {
            throw new \InvalidArgumentException('Invalid notification data');
        }
        if (! config('fcm.inbox')) {
            return;
        }
        DB::afterCommit(function () use ($accounts, $eventKey, $category, $title, $body, $route, $groupId, $thread) {
            try {
                if (! $this->ready()) {
                    return;
                }
                $payload = compact('category', 'title', 'body', 'route') + [
                    'event_hash' => hash('sha256', $eventKey), 'group_id' => $groupId,
                ];
                if ($category === 'chat' && Schema::hasColumn(self::INBOX, 'thread_key')) {
                    $payload['thread_key'] = $groupId ? 'group:'.$groupId : $thread;
                }
                $stream = LazyCollection::make(function () use ($accounts) { yield from $accounts; });
                foreach ($stream->values()->chunk(100) as $chunk) {
                    $batch = [];
                    foreach ($chunk as [$role, $id]) {
                        $account = new MobileAccount($role, $id);
                        $batch[$role][$id] = $account;
                    }
                    foreach ($batch as $role => $targets) {
                        $query = $role === 'staff' ? User::query()->where('status', 'active')
                            : Siswa::query()->where('is_active', true)->whereIn('status', ['active', 'graduated']);
                        foreach ($query->whereKey(array_keys($targets))->pluck('id') as $id) {
                            $this->persist($targets[$id], $payload);
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Mobile notification enqueue failed', ['exception' => $e::class]);
            }
        });
    }

    private function persist(MobileAccount $account, array $payload): void
    {
        DB::transaction(function () use ($account, $payload) {
            $key = $account->scope() + ['event_hash' => $payload['event_hash']];
            $now = now();
            if (! DB::table(self::INBOX)->insertOrIgnore($key + $payload + ['created_at' => $now])
                || ! config('fcm.enabled') || ! $this->allowed($this->preferences($account), $payload['category'], $payload['thread_key'] ?? null)) {
                return;
            }
            $id = DB::table(self::INBOX)->where($key)->value('id');
            $account->devices()->select(['id', 'access_token_id'])->chunkById(100, function ($devices) use ($id, $now) {
                DB::table(self::QUEUE)->insert($devices->map(fn ($device) => [
                    'notification_id' => $id, 'device_id' => $device->id, 'access_token_id' => $device->access_token_id,
                    'due_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ])->all());
            });
        }, 3);
    }

    public function direct(Chat $chat): void
    {
        if ((bool) $chat->receiver_user_id === (bool) $chat->receiver_siswa_id) {
            return;
        }
        $staff = (bool) $chat->receiver_user_id;
        $id = $chat->receiver_user_id ?: $chat->receiver_siswa_id;
        if ($id !== ($staff ? $chat->sender_user_id : $chat->sender_siswa_id)) {
            $route = $chat->sender_user_id && $chat->receiver_siswa_id || $chat->sender_siswa_id && $staff ? '/chat' : '/notifications';
            $thread = $chat->sender_user_id ? 'pamong:'.$chat->sender_user_id : 'siswa:'.$chat->sender_siswa_id;
            $this->enqueueMany([[$staff ? 'staff' : 'siswa', $id]], 'chat:'.$chat->id, 'chat', 'Pesan baru', 'Buka aplikasi untuk membaca pesan.', $route, thread: $thread);
        }
    }

    public function group(ChatGroupMessage $message): void
    {
        $members = ChatGroupMember::query()->where('chat_group_id', $message->chat_group_id)
            ->whereHas('group', fn ($query) => $query->where('is_active', true))->lazyById(100)
            ->map(function ($member) use ($message) {
                if ($member->user_id && (int) $member->user_id !== (int) $message->sender_user_id) {
                    return ['staff', (int) $member->user_id];
                }
                if ($member->siswa_id && (int) $member->siswa_id !== (int) $message->sender_siswa_id) {
                    return ['siswa', (int) $member->siswa_id];
                }
                return null;
            })->filter();
        $this->enqueueMany($members, 'group-chat:'.$message->id, 'chat', 'Pesan grup baru', 'Buka aplikasi untuk membaca pesan.', '/notifications', $message->chat_group_id);
    }
}
