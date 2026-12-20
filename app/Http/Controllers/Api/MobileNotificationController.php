<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\{AnnouncementService, MobileAccount, MobileChatAccess, MobileDomainEvents};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use App\Services\MobileNotificationService as Inbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MobileNotificationController extends Controller
{
    public function __construct(private Inbox $service) {}

    private function account(Request $request): MobileAccount
    {
        $account = MobileAccount::from($request);
        abort_unless($this->service->ready(), 503, 'Notifikasi belum tersedia.');
        return $account;
    }

    private function items(Request $request)
    {
        return DB::table(Inbox::INBOX)->where($this->account($request)->scope())->whereNull('deleted_at');
    }

    public function index(Request $request): JsonResponse
    {
        $query = $this->items($request);
        $data = $request->validate([
            'category' => ['sometimes', 'string', Rule::in(Inbox::CATEGORIES)],
            'q' => ['nullable', 'string', 'max:100'],
            'important' => ['sometimes', 'boolean'],
            'unread' => ['sometimes', 'boolean'], 'page' => ['integer', 'between:1,1000000'],
            'per_page' => ['integer', 'between:1,100'],
        ]);
        $unread = (clone $query)->whereNull('read_at')->count();
        if (isset($data['category'])) {
            $query->where('category', $data['category']);
        }
        if ($request->boolean('unread')) {
            $query->whereNull('read_at');
        }
        $term = trim($data['q'] ?? '');
        if ($term !== '') {
            // Group the OR inside the account/deletion scope. Use an explicit
            // escape character so SQLite and MySQL treat wildcards literally.
            $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($q) => $q->whereRaw("LOWER(title) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(body) LIKE LOWER(?) ESCAPE '!'", [$pattern]));
        }
        if ($request->boolean('important')) {
            $service = app(AnnouncementService::class);
            if ($service->ready()) {
                $query->where('category', 'announcement')->whereIn('event_hash',
                    $service->visible(MobileAccount::from($request))->where('priority', 'important')
                        ->select('mobile_announcements.event_hash'));
            } else {
                $query->whereRaw('1 = 0');
            }
        }
        $page = $query->orderByDesc('id')->paginate($data['per_page'] ?? 20, $this->columns());
        $this->present($request, $page->getCollection());
        return response()->json(['data' => $page->items(), 'meta' => [
            'unread_count' => $unread, 'total' => $page->total(), 'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(), 'per_page' => $page->perPage(),
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $item = $this->items($request)->where('id', $id)->first($this->columns());
        abort_unless($item, 404);
        $this->present($request, collect([$item]));
        return response()->json(['data' => $item])->header('Cache-Control', 'private, no-store');
    }

    private function columns(): array
    {
        $columns = ['id', 'title', 'body', 'category', 'route', 'created_at', 'read_at', 'event_hash', 'group_id', 'account_role', 'account_id'];
        if (Schema::hasColumn(Inbox::INBOX, 'thread_key')) $columns[] = 'thread_key';
        return $columns;
    }

    private function present(Request $request, Collection $items): void
    {
        $account = MobileAccount::from($request);
        $hashes = $items->where('category', 'announcement')->pluck('event_hash');
        $service = app(AnnouncementService::class);
        $announcements = $hashes->isEmpty() || !$service->ready() ? [] : $service->visible($account)
            ->whereIn('event_hash', $hashes)->select('mobile_announcements.id', 'event_hash', 'priority')
            ->toBase()->get()->keyBy('event_hash');
        $domain = app(MobileDomainEvents::class);
        $hashes = $items->whereNotIn('category', ['chat', 'announcement'])->pluck('event_hash');
        $events = $hashes->isEmpty() || !Schema::hasTable('mobile_domain_events') ? [] : DB::table('mobile_domain_events')
            ->whereIn('event_hash', $hashes)->get()->keyBy('event_hash');
        $canChat = $request->user()->tokenCan('mobile-chat');
        $groups = $canChat ? MobileChatAccess::memberships($account, $items->where('category', 'chat')
            ->pluck('group_id')->filter()->unique()->all()) : [];
        $threads = [];
        foreach ($items as $item) {
            $item->title = \App\Services\KbmEvidence::display($item->title);
            $item->body = \App\Services\KbmEvidence::display($item->body);
            $item->target = null;
            $item->important = false;
            if ($item->category === 'announcement') {
                $announcement = $announcements[$item->event_hash] ?? null;
                $item->important = $announcement?->priority === 'important';
                $item->announcement_id = $announcement?->id;
                if ($item->announcement_id) $item->target = ['type' => 'announcement', 'id' => (int) $item->announcement_id];
            } elseif ($item->category === 'chat') {
                $key = $item->group_id ? 'group:'.$item->group_id : ($item->thread_key ?? '');
                if ($canChat) {
                    if ($item->group_id) {
                        $item->target = MobileChatAccess::target($account, $item, $groups);
                    } else {
                        if (!array_key_exists($key, $threads)) $threads[$key] = MobileChatAccess::target($account, $item);
                        $item->target = $threads[$key];
                    }
                }
                $item->thread_key = $item->target ? $key : null;
            } elseif (isset($events[$item->event_hash])) {
                $item->target = $domain->target($item, $events[$item->event_hash]);
            }
            unset($item->group_id, $item->event_hash, $item->account_role, $item->account_id);
            $item->created_at = Carbon::parse($item->created_at)->toIso8601String();
            $item->read_at = $item->read_at ? Carbon::parse($item->read_at)->toIso8601String() : null;
            if (! in_array($item->route, Inbox::ROUTES, true)) {
                $item->route = '/notifications';
            }
        }
    }

    public function unread(Request $request): JsonResponse
    {
        return response()->json(['data' => ['unread_count' => $this->items($request)->whereNull('read_at')->count()]]);
    }

    public function read(Request $request, ?string $id = null): JsonResponse
    {
        $items = $this->items($request);
        if ($id !== null) {
            abort_unless($items->where('id', $id)->exists(), 404);
        }
        return response()->json(['data' => ['updated' => $items->whereNull('read_at')->update(['read_at' => now()])]]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        abort_unless($this->items($request)->where('id', $id)->update(['deleted_at' => now(), 'title' => '', 'body' => '']), 404);
        return response()->json(['data' => ['deleted' => true]]);
    }

    public function preferences(Request $request): JsonResponse
    {
        $account = $this->account($request);
        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            return response()->json(['data' => $this->service->preferences($account)]);
        }
        $fields = $request->validate([
            'direct_push' => ['sometimes', 'boolean'], 'group_push' => ['sometimes', 'boolean'],
            'thread' => ['required_with:muted', 'string', 'regex:/\A(?:pamong|siswa|group):[1-9][0-9]{0,18}\z/'],
            'muted' => ['required_with:thread', 'boolean'],
            'push_enabled' => ['sometimes', 'boolean'], 'hide_preview' => ['sometimes', 'boolean'],
            'categories' => ['sometimes', 'array:'.implode(',', Inbox::CATEGORIES)], 'categories.*' => ['boolean'],
            'quiet_start' => ['nullable', 'date_format:H:i'], 'quiet_end' => ['nullable', 'date_format:H:i'],
        ]);
        $prefs = DB::transaction(function () use ($account, $fields) {
            DB::table(Inbox::PREFS)->insertOrIgnore($account->scope() + ['settings' => '{}']);
            DB::table(Inbox::PREFS)->where($account->scope())->lockForUpdate()->first();
            $prefs = $this->service->preferences($account);
            if (isset($fields['thread'])) {
                $threads = array_diff($prefs['muted_threads'], [$fields['thread']]);
                if ($fields['muted']) $threads[] = $fields['thread'];
                if (count($threads) > 500) throw ValidationException::withMessages(['thread' => 'Maksimal 500 percakapan.']);
                $prefs['muted_threads'] = array_values($threads);
                unset($fields['thread'], $fields['muted']);
            }
            $prefs = array_replace_recursive($prefs, $fields);
            $prefs['direct_push'] = (bool) $prefs['direct_push'];
            $prefs['group_push'] = (bool) $prefs['group_push'];
            $start = $prefs['quiet_start'];
            $end = $prefs['quiet_end'];
            if (($start || $end) && (! $start || ! $end || $start === $end)) {
                throw ValidationException::withMessages(['quiet_end' => 'Isi kedua jam dengan waktu berbeda.']);
            }
            $prefs['push_enabled'] = (bool) $prefs['push_enabled'];
            $prefs['hide_preview'] = (bool) $prefs['hide_preview'];
            $prefs['categories'] = array_map('boolval', $prefs['categories']);
            DB::table(Inbox::PREFS)->where($account->scope())->update(['settings' => json_encode($prefs, JSON_THROW_ON_ERROR)]);
            return $prefs;
        }, 3);
        return response()->json(['data' => $prefs]);
    }
}
