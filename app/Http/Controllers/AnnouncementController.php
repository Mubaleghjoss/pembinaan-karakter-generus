<?php

namespace App\Http\Controllers;

use App\Models\MobileAnnouncement as Announcement;
use App\Models\User;
use App\Services\AnnouncementService;
use App\Services\MobileAccount;
use App\Services\MobileNotificationService;
use App\Support\TargetGrade;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AnnouncementController extends Controller
{
    public function __construct(private AnnouncementService $service)
    {
        $this->middleware(function (Request $request, $next) {
            if ($request->is('api/*')) MobileAccount::from($request);
            if (!in_array($request->route()->getActionMethod(), ['file', 'index', 'detail', 'read', 'unread'], true)) {
                $user = $request->user();
                abort_unless($user instanceof User && $user->isActive() && $user->isAdmin(), 403);
            }
            abort_unless($this->service->ready(), 503);
            return $next($request);
        });
    }

    private function audience(Request $request): array
    {
        $type = $request->input('audience.type');
        $group = in_array($type, ['grade', 'pamong', 'kelompok'], true);
        $data = $request->validate([
            'audience' => 'required|array:type,role,target_id,grade',
            'audience.type' => 'required|in:all,role,grade,pamong,kelompok,individual',
            'audience.role' => ['exclude_if:audience.type,all', 'required', $group ? 'in:siswa,ortu' : 'in:staff,siswa,ortu'],
            'audience.grade' => ['exclude_unless:audience.type,grade', 'required', Rule::in(TargetGrade::values())],
            'audience.target_id' => 'exclude_unless:audience.type,pamong,kelompok,individual|required|integer|min:1',
        ]);
        return $data['audience'];
    }

    public function preview(Request $request)
    {
        return ['data' => $this->service->preview($this->audience($request))];
    }

    public function manage(Request $request, ?int $id = null)
    {
        $request->validate(['page' => 'integer|min:1|max:1000000']);
        $item = $id !== null ? Announcement::findOrFail($id) : null;
        $items = $item && $request->is('api/*') ? null : Announcement::latest('id')->paginate(20);
        if ($request->is('api/*')) return $item ? ['data' => $item] : $items;
        $stats = $item ? $this->service->stats($item) : null;
        $preview = $item ? $this->service->preview($item->audience) : null;
        return view('admin.broadcast.announcements', compact('item', 'items', 'stats', 'preview'));
    }

    public function stats(int $id)
    {
        return ['data' => $this->service->stats(Announcement::findOrFail($id))];
    }

    private function result(Request $request, Announcement $item)
    {
        return $request->is('api/*') ? response()->json(['data' => $item->refresh()])
            : redirect()->route('admin.announcements.show', $item->id)->with('success', 'Pengumuman disimpan.');
    }

    public function save(Request $request, ?int $id = null)
    {
        $audience = $this->audience($request);
        $data = $request->validate([
            'title' => 'required|string|max:120', 'body' => 'required|string|max:10000',
            'priority' => 'required|in:normal,important',
            'link' => ['nullable', 'string', 'max:2048', 'url:https', 'regex:~^https://[a-z0-9.-]+(?:[/?#][^\s\\\\]*)?$~iD'],
            'image' => 'nullable|file|image|mimes:jpg,jpeg,png,webp|max:4096',
            'pdf' => 'nullable|file|mimes:pdf|mimetypes:application/pdf|max:10240',
        ]);
        $item = DB::transaction(function () use ($request, $data, $audience, $id) {
            $item = $id !== null ? Announcement::lockForUpdate()->findOrFail($id) : new Announcement(['created_by' => $request->user()->id]);
            abort_if($item->publish_at, 409);
            foreach (['image', 'pdf'] as $kind) {
                unset($data[$kind]);
                if ($file = $request->file($kind)) {
                    $old = $item->$kind;
                    $data[$kind] = $file->store('announcements', 'local');
                    abort_unless($data[$kind], 500);
                    if ($old) DB::afterCommit(fn () => Storage::disk('local')->delete($old));
                }
            }
            $item->fill($data + ['audience' => $audience, 'link' => null])->save();
            return $item;
        });
        return $this->result($request, $item);
    }

    public function publish(Request $request, int $id)
    {
        $request->validate(['publish_at' => 'nullable|date_format:Y-m-d\TH:i|after:now', 'expires_at' => 'nullable|date_format:Y-m-d\TH:i|after:now']);
        $start = $request->filled('publish_at') ? Carbon::parse($request->input('publish_at')) : now();
        $end = $request->filled('expires_at') ? Carbon::parse($request->input('expires_at')) : null;
        if ($end && $end <= $start) throw ValidationException::withMessages(['expires_at' => 'Akhir harus setelah waktu terbit.']);
        $item = DB::transaction(function () use ($request, $id, $start, $end) {
            $item = Announcement::lockForUpdate()->findOrFail($id);
            abort_if($item->publish_at, 409);
            if (!$this->service->preview($item->audience)['total']) throw ValidationException::withMessages(['audience' => 'Tidak ada penerima.']);
            $item->update(['publish_at' => $start, 'expires_at' => $end]);
            if (!$request->filled('publish_at')) $this->service->publish($id, $start->copy()->startOfMinute());
            return $item;
        });
        return $this->result($request, $item);
    }

    private function download(Announcement $item, string $kind)
    {
        $disk = Storage::disk('local');
        $path = $item->$kind;
        abort_unless($path && $disk->exists($path), 404);
        return $disk->download($path, 'pengumuman-'.$item->id.'.'.pathinfo($path, PATHINFO_EXTENSION), [
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store', 'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function adminFile(int $id, string $kind)
    {
        return $this->download(Announcement::findOrFail($id), $kind);
    }

    public function file(Request $request, int $id, string $kind)
    {
        return $this->download($this->service->visible(MobileAccount::from($request))->findOrFail($id), $kind);
    }

    private function resource(Announcement $item): array
    {
        return $item->only(['id', 'title', 'body', 'link', 'priority', 'published_at', 'expires_at', 'has_image', 'has_pdf'])
            + ['read_at' => $item->read_at ? Carbon::parse($item->read_at)->toJSON() : null];
    }

    public function index(Request $request)
    {
        $request->validate(['page' => 'integer|min:1|max:1000000', 'per_page' => 'integer|min:1|max:100', 'unread' => 'boolean']);
        $query = $this->service->visible(MobileAccount::from($request));
        $unread = (clone $query)->whereNull('read_at')->count();
        if ($request->boolean('unread')) $query->whereNull('read_at');
        $page = $query->orderByDesc('published_at')->orderByDesc('announcement_id')->paginate($request->integer('per_page', 20));
        return ['data' => $page->getCollection()->map(fn ($item) => $this->resource($item)), 'meta' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
            'per_page' => $page->perPage(), 'unread_count' => $unread,
        ]];
    }

    public function detail(Request $request, int $id)
    {
        return ['data' => $this->resource($this->service->visible(MobileAccount::from($request))->findOrFail($id))];
    }

    public function unread(Request $request)
    {
        return ['data' => ['unread_count' => $this->service->visible(MobileAccount::from($request))->whereNull('read_at')->count()]];
    }

    public function read(Request $request, ?int $id = null)
    {
        $account = MobileAccount::from($request);
        $live = Announcement::live();
        if ($id !== null) {
            $this->service->visible($account)->findOrFail($id);
            $live->whereKey($id);
        }
        $updated = DB::transaction(function () use ($account, $live) {
            $targets = DB::table(AnnouncementService::TARGETS)->where($account->scope());
            $updated = (clone $targets)->whereIn('announcement_id', (clone $live)->select('id'))->whereNull('read_at')->update(['read_at' => now()]);
            DB::table(MobileNotificationService::INBOX)->where($account->scope())->whereNull('deleted_at')->whereNull('read_at')
                ->whereIn('event_hash', $live->whereIn('id', $targets->whereNotNull('read_at')->select('announcement_id'))->select('event_hash'))
                ->update(['read_at' => now()]);
            return $updated;
        });
        return ['data' => compact('updated')];
    }
}
