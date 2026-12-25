<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\DeskAttendance;
use App\Services\DeskEventRecap;
use App\Services\DeskReportsExport;
use App\Services\EventCapture;
use App\Services\EventPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class DeskEventController extends Controller
{
    private const SELECTOR = ['source'=>'required|string|in:kbm,activity','id'=>'required|string|max:36'];
    private const VERSION = ['version'=>'required|string|size:64'];

    public function __construct(private EventPolicy $policy, private DeskEventRecap $recap) {}

    public function callAction($method, $parameters)
    {
        try {
            $user = auth('web')->user();
            abort_unless($user instanceof User && $user === request()->user() && !auth('siswa')->check() && !auth('ortu')->check(), 403);
            $response = parent::callAction($method, $parameters);
        } catch (Throwable $e) {
            // Never redirect with input, or return model, exception or evidence details.
            $code = match (true) {
                $e instanceof ModelNotFoundException => 404,
                $e instanceof HttpExceptionInterface => $e->getStatusCode(),
                $e instanceof ValidationException, $e instanceof \InvalidArgumentException => 422,
                default => 500,
            };
            if ($code >= 500) {
                logger()->error('Desk event failed', ['exception'=>$e::class]);
            }
            $message = match ($code) {
                409 => 'Jadwal atau catatan berubah, ditutup, atau bentrok dengan presensi harian. Muat ulang acara.',
                422 => 'Periksa data, identitas, lokasi atau alasan. Untuk laporan besar gunakan XLSX.',
                default => 'Presensi tidak tersedia.',
            };
            $response = request()->expectsJson() ? response()->json(['success'=>false,'message'=>$message], $code)
                : response($message, $code);
        }
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        return $response;
    }

    private function actor(bool $lock = false): User
    {
        $user = User::whereKey(auth('web')->id())->where('status', 'active')->when($lock, fn ($q) => $q->lockForUpdate())->first();
        abort_unless($user && !$user->isLocked() && !$user->must_change_password, 403);
        $role = $user->role()->where('is_active', true)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        abort_unless($role && in_array($role->name, User::attendanceRoleNames(), true), 403);
        return $user->setRelation('role', $role);
    }

    private function input(Request $request, array $rules): array
    {
        $fields = $request->all();
        if (is_int($fields['id'] ?? null)) {
            $fields['id'] = (string) $fields['id'];
        }
        return Validator::make($fields, $rules)->validate();
    }

    private function scoped(Request $request, callable $callback, array $rules = [], bool $lock = false)
    {
        $data = $this->input($request, self::SELECTOR + $rules);
        return DB::transaction(function () use ($data, $callback, $lock) {
            $event = $this->policy->resolve($data['source'], $data['id']);
            $actor = $this->actor($lock);
            $flags = $actor->isAdmin() ? array_keys(EventPolicy::FLAGS) : ($event['officers'][$actor->id] ?? []);
            abort_unless($flags, 403);
            abort_unless($event['enabled'], 409);
            abort_if(isset($data['version']) && $data['version'] !== $event['version'], 409);
            return $callback($event, $flags, $actor, $data);
        });
    }

    public function index(Request $request)
    {
        $actor = $this->actor();
        $today = now(DeskAttendance::ZONE)->toDateString();
        $date = $this->input($request, ['date'=>'sometimes|date_format:Y-m-d'])['date'] ?? $today;
        $items = $this->recap->listing($this->policy->candidates($date, $date), $actor);
        return response()->view('desk.event.list', $items + compact('today','date'));
    }

    public function show(Request $request)
    {
        $view = $this->scoped($request, function ($event, $flags, $actor, $data) {
            $methods = $event['live'] ? array_intersect($event['methods'], $flags) : [];
            $manual = in_array('manual', $methods, true);
            $correct = $manual && in_array('correct', $flags, true);
            $export = in_array('export', $flags, true);
            $window = in_array('reopen', $flags, true) && $event['date'] === now(DeskAttendance::ZONE)->toDateString()
                && ($event['live'] || $event['closed']);
            $kind = $data['kind'] ?? ($event['student_ids'] ? 'siswa' : 'pamong');
            $q = $data['q'] ?? '';
            $card = DeskEventRecap::card($event);
            $people = $manual || $export ? $this->recap->participants($event, $kind, $q, (int) ($data['page'] ?? 1))
                ->appends($card['params'] + compact('kind','q')) : null;
            return $card + compact('methods','manual','correct','export','window','kind','q','people') + [
                'version'=>$event['version'], 'counts'=>$this->recap->summary($event), 'labels'=>DeskEventRecap::LABELS,
            ];
        }, ['kind'=>'sometimes|in:siswa,pamong','q'=>'nullable|string|max:60','page'=>'sometimes|integer|between:1,100000']);
        return response()->view('desk.event.show', $view);
    }

    public function monitor(Request $request)
    {
        return $this->scoped($request, fn ($event) => response()->json([
            'counts'=>$this->recap->summary($event), 'state'=>DeskEventRecap::card($event)['state'],
        ]), self::VERSION);
    }

    public function export(Request $request, string $format, DeskReportsExport $writer)
    {
        [$day, $tables] = $this->scoped($request, function ($event, $flags) {
            abort_unless(in_array('export', $flags, true), 403);
            return [$event['date'], $this->recap->tables($event)];
        }, self::VERSION);
        return $writer->download($day, $format, $tables);
    }

    public function capture(Request $request, string $method, EventCapture $capture)
    {
        // EventCapture repeats authorization and version checks under the final write lock.
        [$selector, $actor] = $this->scoped($request, function ($event, $flags, $actor, $data) use ($method) {
            abort_unless(in_array($method, $flags, true) && in_array($method, $event['methods'], true), 403);
            return [$data, $actor];
        }, self::VERSION);
        if ($method === 'manual') {
            $data = $this->input($request, ['kind'=>'required|in:siswa,pamong','subject_id'=>'required|integer|min:1',
                'status'=>'required|string','correct'=>'sometimes|boolean','note'=>'nullable|string|max:300']);
            $message = $capture->manual($selector, $data['kind'], (int) $data['subject_id'], $data['status'], $actor,
                $data['note'] ?? '', (bool) ($data['correct'] ?? false));
        } else {
            $message = $capture->scan($selector, $method, $request->only(['qr','token','descriptor','location','proof_image','client_captured_at']), $actor);
        }
        return $request->expectsJson() ? response()->json(['success'=>true,'message'=>$message])
            : redirect()->route('desk.event', array_intersect_key($selector, self::SELECTOR) + ($method === 'manual' ? ['kind'=>$data['kind']] : []))
                ->with('event_saved', true);
    }

    public function window(Request $request, string $action)
    {
        $params = $this->scoped($request, function ($event, $flags, $actor, $data) use ($action) {
            abort_unless(in_array('reopen', $flags, true), 403);
            $now = CarbonImmutable::now(DeskAttendance::ZONE);
            $reopen = $action === 'reopen';
            abort_unless($event['date'] === $now->toDateString() && ($reopen ? $event['closed'] : $event['live']), 409);
            $rule = $event['rule'];
            $revision = $rule->revision + 1;
            $until = $reopen ? $now->addMinutes(15)->min($now->endOfDay()) : null;
            DB::table('desk_attendance_rules')->where('id', $rule->id)->update(['closed_by_staff'=>true,
                'reopened_until'=>$until, 'revision'=>$revision, 'updated_at'=>now()]);
            DB::table('desk_event_audit')->insert(['rule_id'=>$rule->id,'revision'=>$revision,'kind'=>'event',
                'subject_id'=>0,'entry_id'=>0,'actor_id'=>$actor->id,'action'=>$action,'method'=>'manual',
                'status'=>$reopen ? 'open' : 'closed','note'=>$data['note'],'created_at'=>$now]);
            return array_intersect_key($event, self::SELECTOR);
        }, self::VERSION + ['note'=>'required|string|max:300'], true);
        return $request->expectsJson() ? response()->json(['success'=>true]) : redirect()->route('desk.event', $params);
    }
}
