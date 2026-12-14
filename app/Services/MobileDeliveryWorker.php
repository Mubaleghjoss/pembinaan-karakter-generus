<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;

final class MobileDeliveryWorker
{
    public function __construct(private MobileNotificationService $inbox, private FcmService $fcm) {}

    private function due()
    {
        return DB::table(MobileNotificationService::QUEUE)->whereIn('status', ['pending', 'sending'])->where('due_at', '<=', now());
    }

    public function run(int $limit = 50): int
    {
        if (! config('fcm.enabled') || ! $this->inbox->ready()) {
            return 0;
        }
        $count = 0;
        $start = microtime(true);
        foreach ($this->due()->orderBy('due_at')->orderBy('id')->limit(max(1, min(200, $limit)))->get() as $job) {
            if (microtime(true) - $start >= 40) {
                break;
            }
            // Claim each lease immediately before I/O. Fence stale workers by attempt number.
            $attempt = $job->attempts + 1;
            if (! $this->due()->where('id', $job->id)->where('attempts', $job->attempts)->update([
                'status' => 'sending', 'due_at' => now()->addMinutes(3), 'updated_at' => now(), 'attempts' => $attempt,
            ])) {
                continue;
            }
            $count++;
            try {
                $result = $attempt > 5 ? ['status' => 'failed'] : $this->deliver($job);
            } catch (\Throwable $e) {
                Log::warning('Mobile push failed', ['delivery' => $job->id, 'exception' => $e::class]);
                $result = ['status' => $attempt >= 5 ? 'failed' : 'pending', 'due_at' => now()->addMinutes(2 ** ($attempt - 1))];
            }
            DB::table(MobileNotificationService::QUEUE)->where('id', $job->id)->where('status', 'sending')
                ->where('attempts', $attempt)->update($result + ['updated_at' => now()]);
        }
        return $count;
    }

    private function deliver(object $job): array
    {
        $skip = ['status' => 'skipped'];
        $item = DB::table(MobileNotificationService::INBOX)->where('id', $job->notification_id)
            ->whereNull('deleted_at')->whereNull('read_at')->first();
        if (! $item || ! in_array($item->route, MobileNotificationService::ROUTES, true)) {
            return $skip;
        }
        if (!in_array($item->category, ['chat', 'announcement'], true) && !app(MobileDomainEvents::class)->mayDeliver($item)) {
            return $skip;
        }
        $account = new MobileAccount($item->account_role, $item->account_id);
        $prefs = $this->inbox->preferences($account);
        if (! $this->inbox->allowed($prefs, $item->category, $item->thread_key ?? ($item->group_id ? 'group:'.$item->group_id : null))) {
            return $skip;
        }
        $start = $prefs['quiet_start'];
        $end = $prefs['quiet_end'];
        $now = now('Asia/Jakarta');
        $time = $now->format('H:i');
        if ($start && $end && ($start < $end ? ($time >= $start && $time < $end) : ($time >= $start || $time < $end))) {
            $until = $now->copy()->setTimeFromTimeString($end.':00');
            if ($until <= $now) {
                $until->addDay();
            }
            return ['status' => 'pending', 'due_at' => $until->setTimezone(config('app.timezone')), 'attempts' => $job->attempts];
        }
        $token = PersonalAccessToken::find($job->access_token_id);
        $ttl = config('sanctum.expiration');
        if (! $token || $token->tokenable_type !== $account->ownerClass() || (int) $token->tokenable_id !== $account->id
            || $token->expires_at?->isPast() || ($ttl && $token->created_at->lte(now()->subMinutes($ttl)))
            || ! $token->tokenable || MobileAccount::roleOf($token->tokenable, $token) !== $account->role) {
            return $skip;
        }
        if ($item->category === 'chat' && (!$token->can('mobile-chat') || !MobileChatAccess::target($account, $item))) {
            return $skip;
        }
        $binding = $account->devices()->whereKey($job->device_id)->where('access_token_id', $token->id);
        $device = (clone $binding)->first();
        if (! $device || ! config('fcm.enabled')) {
            return $skip;
        }
        if ($item->category === 'announcement' && !app(AnnouncementService::class)->mayDeliver($item)) {
            return $skip;
        }
        $sent = $this->fcm->send($device->token, 'PKG', 'Ada pemberitahuan baru. Buka aplikasi.', [
            'notification_id' => (string) $item->id, 'route' => $prefs['hide_preview'] ? '/notifications' : $item->route,
            'category' => $item->category, 'action' => 'open_notification',
        ]);
        if (! $sent) {
            // Encrypted ciphertext changes even on same-session re-registration.
            $revoked = $binding->where('token', $device->getRawOriginal('token'))->update(['revoked_at' => now()]);
            return $revoked ? ['status' => 'revoked'] : $skip;
        }
        return ['status' => 'sent'];
    }
}
