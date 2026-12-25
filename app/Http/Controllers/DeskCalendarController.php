<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\KbmController;
use App\Http\Controllers\DeskCalendar\{Activities, AdminSession, Duties, Periods, Revisions};
use App\Models\AttendanceSchedule;
use App\Models\ScheduleReminder;
use App\Models\TeacherProfile;
use App\Models\TeacherScheduleSession;
use App\Services\DeskAttendance;
use App\Services\EventPolicy;
use App\Services\KbmPlanner;
use App\Services\KbmTargets;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpFoundation\InputBag;

final class DeskCalendarController extends KbmController
{
    use AdminSession;

    public function __construct(
        private Activities $activities, private Periods $periods,
        private Duties $duties, private Revisions $revisions,
        private DeskAttendance $desk, private EventPolicy $policy,
    ) {}

    public function callAction($method, $parameters)
    {
        $this->role(request());
        try {
            $response = parent::callAction($method, $parameters);
        } catch (ValidationException|HttpExceptionInterface $e) {
            $status = $e instanceof ValidationException ? 422 : $e->getStatusCode();
            if (!in_array($status, [409, 422], true) || request()->expectsJson()) {
                throw $e;
            }
            $message = $e instanceof ValidationException ? $e->validator->errors()->first() : $e->getMessage();
            $response = response()->view('desk.calendar.error', compact('message'), $status);
        }
        return $response->header('Cache-Control', 'private, no-store');
    }

    // Preserve the web session, route and user resolver, but not unrelated query/form fields.
    private function scoped(Request $request, array $fields): Request
    {
        $copy = $request->duplicate([], [], null, null, []);
        $copy->setJson(new InputBag());
        return $copy->replace($fields);
    }

    public function index(Request $request)
    {
        $types = ['kbm' => 'KBM', 'pkg_monthly' => 'PKG bulanan', 'extra_activity' => 'Kegiatan tambahan',
            'legacy' => 'Presensi lama', 'agenda' => 'Agenda', 'holiday' => 'Libur', 'declined' => 'Guru berhalangan'];
        $input = $request->validate([
            'month' => 'sometimes|date_format:Y-m', 'date' => 'sometimes|date_format:Y-m-d',
            'type' => 'nullable|string|in:'.implode(',', array_keys($types)), 'q' => 'nullable|string|max:80',
            'template' => 'sometimes|integer|min:1', 'plan' => 'sometimes|uuid', 'page' => 'sometimes|integer|between:1,100000',
        ]);
        $today = CarbonImmutable::now('Asia/Jakarta')->toDateString();
        $date = $input['date'] ?? null;
        $month = $input['month'] ?? substr($date ?? $today, 0, 7);
        abort_if($date && substr($date, 0, 7) !== $month, 422, 'Tanggal di luar bulan yang dipilih.');
        $first = CarbonImmutable::parse($month.'-01', 'Asia/Jakarta')->locale('id');
        $last = $first->endOfMonth()->toDateString();
        $supported = $month === '2026-12' || str_starts_with($month, '2027-');
        $scope = $this->scoped($request, compact('month'));
        $plans = $this->periods->index($this->scoped($request, ['page' => $input['page'] ?? 1]))->getData(true)['data'];
        $plan = isset($input['plan']) ? $this->periods->index($this->scoped($request, ['id' => $input['plan']]))->getData(true)['data'] : null;
        $monthly = $plan && $plan['period'] == ['from' => $first->toDateString(), 'to' => $last];
        $events = [];
        $add = function ($day, $type, $title, $time, $row = [], $declined = false) use (&$events, $input) {
            $filter = $input['type'] ?? null;
            if ($filter && $filter !== $type && !($declined && $filter === 'declined')) {
                return;
            }
            if (mb_stripos($title.' '.($row['location'] ?? ''), $input['q'] ?? '') !== false) {
                $events[$day][] = compact('type', 'title', 'time', 'row', 'declined');
            }
        };
        $sessions = TeacherScheduleSession::inSessionDays($first->toDateString(), $last)->where('status', 'scheduled')
            ->whereHas('period', fn ($q) => $q->where('status', 'published'))->with('assignments.teacher')->get();
        $lessons = DB::table('kbm_lessons')->whereIn('session_id', $sessions->modelKeys())->pluck('id', 'session_id');
        foreach ($sessions as $session) {
            $names = $session->assignments->map(fn ($a) => $a->teacher?->publicDisplayName())->filter()->implode(', ');
            $add($session->session_date->toDateString(), 'kbm', strtoupper($session->rombel).' · '.($names ?: 'Tanpa guru'),
                substr($session->start_time, 0, 5), ['id' => $session->id, 'lesson' => $lessons->get($session->id),
                    'location' => $session->location, 'end_time' => substr($session->end_time, 0, 5)],
                $session->assignments->contains('confirmation_status', 'declined'));
        }
        $activityIds = [];
        foreach ($this->activities->index($scope)->getData(true)['data']['records'] as $row) {
            $add($row['date'], $row['type'], $row['title'], $row['start_time'], $row);
            if ($date === $row['date']) {
                $activityIds[] = $row['id'];
            }
        }
        $history = DB::table('kbm_activity_revisions')->whereIn('activity_id', $activityIds)->orderByDesc('revision')->get()
            ->map(fn ($r) => json_decode($r->snapshot, true))->groupBy('id');
        $reminders = ScheduleReminder::where('is_active', true)->where('start_date', '<', $first->addMonth()->toDateString())
            ->where(fn ($q) => $q->where('end_date', '>=', $first->toDateString())->orWhere('start_date', '>=', $first->toDateString()))->get();
        foreach ($reminders as $item) {
            $end = min($last, ($item->end_date ?? $item->start_date)->toDateString());
            for ($d = max($first, CarbonImmutable::instance($item->start_date)); $d->toDateString() <= $end; $d = $d->addDay()) {
                $add($d->toDateString(), 'agenda', $item->title, $item->start_time?->format('H:i'), ['location' => $item->location]);
            }
        }
        $holidays = DB::table('kbm_plans')->whereNotNull('published_at')->whereNotNull('settings->excluded_dates')
            ->select('settings->excluded_dates as holidays')->get()->flatMap(fn ($r) => json_decode($r->holidays, true) ?: [])->unique();
        foreach ($holidays as $day) {
            if (str_starts_with($day, $month.'-')) {
                $add($day, 'holiday', 'Libur KBM terbit', '');
            }
        }
        $excluded = $monthly ? $plan['excluded_dates'] : [];
        foreach (array_diff($excluded, $holidays->all()) as $day) {
            $add($day, 'holiday', 'Libur draf', '');
        }
        // Read-only projection: no backfill, event grants or new scan identities.
        $windows = AttendanceSchedule::where('is_active', true)->overlappingDateRange($first->toDateString(), $last)
            ->get(['id','name','days','start_date','end_date','open_time','close_time','late_threshold','target_audience']);
        $defaults = null;
        $days = [];
        for ($d = $first; $d->toDateString() <= $last; $d = $d->addDay()) {
            $day = $d->toDateString();
            foreach ($windows as $window) {
                if (!$window->isDateActive($day) || ($window->days && (!is_array($window->days)
                    || !in_array(strtolower($d->format('l')), $window->days, true)))) {
                    continue;
                }
                $open = $window->open_time->format('H:i');
                $close = $window->close_time->format('H:i');
                $late = $window->late_threshold->format('H:i');
                $minutes = (int) $d->setTimeFromTimeString($open)->diffInMinutes($d->setTimeFromTimeString($late), true);
                $usable = $open < $close && $open <= $late && $late <= $close && $minutes <= 240;
                $add($day, 'legacy', 'Presensi lama · '.$window->name, $open, [
                    'id'=>$window->id, 'end_time'=>$close, 'late'=>$late, 'target'=>$window->targetLabel(), 'usable'=>$usable,
                ]);
                if ($usable && $date === $day && (int) ($input['template'] ?? 0) === $window->id) {
                    $defaults = ['start_time'=>$open, 'end_time'=>$close, 'early'=>0, 'late'=>$minutes, 'after_end'=>0,
                        'audiences'=>array_values(array_filter(['siswa','pamong'], fn ($a) => $a === 'siswa' ? $window->targetsSiswa() : $window->targetsPamong()))];
                }
            }
            $days[$day] = collect($events[$day] ?? [])->sortBy('time')->values();
        }
        abort_if(isset($input['template']) && !$defaults, 409, 'Jadwal lama tidak tersedia untuk tanggal ini.');
        $revisions = $date && $supported ? collect($this->revisions->index($scope)->getData(true)['data']['records'])->keyBy('lesson') : collect();
        $duties = $date && $supported ? collect($this->duties->index($scope)->getData(true)['data'])->where('date', $date) : [];
        $filters = $request->only('type', 'q');
        $context = $filters + $request->only('plan', 'page') + compact('month');
        $nights = TeacherProfile::NIGHTS;
        $grades = KbmTargets::GRADES;
        $keys = array_map(fn ($id) => 'activity:'.$id, $activityIds);
        foreach ($sessions as $session) {
            if ($date === $session->session_date->toDateString()) {
                $keys[] = 'kbm:'.$session->id;
            }
        }
        $eventRules = DB::table('desk_attendance_rules')->whereIn('source_key', $keys)->get()->keyBy('source_key');
        // This editor changes the event itself. Never pre-authorize publication
        // of its new revision from an old (possibly invalidated) public flag.
        foreach ($eventRules as $eventRule) {
            $eventRule->is_public = false;
        }
        return response()->view('desk.calendar.index', compact('first', 'month', 'today', 'date', 'days', 'types', 'filters', 'context', 'defaults',
            'supported', 'plans', 'plan', 'monthly', 'excluded', 'revisions', 'duties', 'history', 'nights', 'grades', 'eventRules')
            + ($date || $plan ? $this->policy->choices() : []));
    }

    private function saved(string $day)
    {
        return to_route('desk.calendar', ['month' => substr($day, 0, 7), 'date' => $day])->with('success', 'Perubahan tersimpan.');
    }

    public function createActivity(Request $request)
    {
        $actor = $this->actor($request)->id;
        $key = 'desk_series_'.$actor;
        if ($request->has('preview_token')) {
            $control = $request->validate(['preview_token'=>'required|uuid', 'confirm'=>'required|accepted']);
            $preview = $request->session()->get($key);
            abort_unless($preview && $control['preview_token'] === $preview['token'] && $preview['expires'] > now()->timestamp,
                409, 'Pratinjau berubah atau kedaluwarsa. Buat ulang.');
            $dates = $preview['dates'];
            DB::transaction(function () use ($request, $preview, $dates) {
                foreach ($dates as $day) {
                    $this->writeActivity($this->scoped($request, ['date'=>$day] + $preview['fields']), null);
                }
            }, 3);
            $request->session()->forget($key);
            return $this->saved($dates[0])->with('success', count($dates).' kegiatan tersimpan.');
        }
        $repeat = $request->validate(['repeat'=>'sometimes|required|string|in:once,weekly,monthly'])['repeat'] ?? 'once';
        if ($repeat === 'once') {
            $request->validate(['repeat_until'=>'prohibited','weekdays'=>'prohibited','monthday'=>'prohibited']);
            return $this->changeActivity($request, null);
        }
        $range = $request->validate([
            'date'=>'required|date_format:Y-m-d|after_or_equal:2000-01-01',
            'repeat_until'=>'required|date_format:Y-m-d|after_or_equal:date|before_or_equal:2100-12-31',
            'weekdays'=>$repeat === 'weekly' ? 'required|array|list|min:1|max:7' : 'prohibited',
            'weekdays.*'=>'required|integer|between:1,7|distinct',
            'monthday'=>$repeat === 'monthly' ? 'required|integer|between:1,31' : 'prohibited',
        ]);
        $start = CarbonImmutable::parse($range['date'], 'Asia/Jakarta');
        $end = CarbonImmutable::parse($range['repeat_until'], 'Asia/Jakarta');
        abort_if($end->gt($start->addDays(365)), 422, 'Maksimal 366 hari.');
        $dates = [];
        for ($d = $start; $d->lte($end); $d = $d->addDay()) {
            if ($repeat === 'weekly' ? in_array($d->dayOfWeekIso, $range['weekdays']) : $d->day === (int) $range['monthday']) {
                $dates[] = $d->toDateString();
            }
        }
        abort_if(!$dates || count($dates) > 52, 422, 'Pilih antara 1 dan 52 tanggal kegiatan.');
        // Only keep validated values server-side. The normal activity writer rechecks
        // every occurrence, target and uniqueness constraint on confirmation.
        $fields = $request->validate([
            'type'=>'required|string|in:pkg_monthly,extra_activity', 'title'=>'required|string|max:120',
            'location'=>'present|nullable|string|max:160', 'grade'=>'present|nullable|string|in:'.implode(',', KbmTargets::GRADES),
            'start_time'=>'required|date_format:H:i', 'end_time'=>'required|date_format:H:i|after:start_time',
            'audiences'=>'required|array|list|min:1|max:6', 'audiences.*'=>'required|string|distinct|in:siswa,ortu,pamong,guru,admin,pengurus',
            'policy_revision'=>'required|integer|in:0', 'cancel'=>'prohibited', 'revision'=>'prohibited',
        ] + EventPolicy::fields());
        $fields['public'] ??= 0;
        abort_if($fields['public'] && !array_intersect(['siswa','pamong'], $fields['audiences']), 422, 'Pilih peserta presensi untuk akses publik.');
        abort_if($fields['grade'] && array_diff($fields['audiences'], ['siswa','ortu','pamong']), 422,
            'Batas kelas hanya untuk Generus, Ortu, dan Pamong binaan.');
        $fields = $this->policy->validateTargets($fields);
        $token = (string) \Illuminate\Support\Str::uuid();
        $request->session()->put($key, compact('token','fields','dates') + ['expires'=>now()->addMinutes(10)->timestamp]);
        return response()->view('desk.calendar.series', compact('token','fields','dates'));
    }

    public function updateActivity(Request $request, string $id)
    {
        $request->validate(['repeat'=>'prohibited','repeat_until'=>'prohibited','weekdays'=>'prohibited','monthday'=>'prohibited']);
        return $this->changeActivity($request, $id);
    }

    private function changeActivity(Request $request, ?string $id)
    {
        return $this->saved(DB::transaction(fn () => $this->writeActivity($request, $id), 3));
    }

    private function writeActivity(Request $request, ?string $id): string
    {
        if ($id && !$request->has('policy_revision') && !$request->boolean('cancel')) {
            $this->checkCurrent('activity', $id);
        }
        $result = $id ? $this->activities->update($request, $id) : $this->activities->store($request);
        $row = $result->getData(true)['data'];
        if (!$row['cancelled'] && array_intersect(['pamong','siswa'], $row['audiences'])) {
            $this->syncPolicy($request, 'activity', $row['id'], !$id && $row['type'] === 'pkg_monthly');
        }
        return $row['date'];
    }

    // A legacy request without policy fields may carry a current rule forward,
    // but must not silently reactivate an already invalidated public grant.
    private function checkCurrent(string $source, string $id): void
    {
        if (DB::table('desk_attendance_rules')->where('source_key', $source.':'.$id)->exists()) {
            abort_if($this->desk->resolve($source, $id)['stale'], 409, 'Konfirmasi ulang aturan presensi di kalender.');
        }
    }

    // Run under the schedule write lock. A second admin's policy changes must not be lost.
    private function syncPolicy(Request $request, string $source, string $id, bool $enable): void
    {
        $session = $this->desk->resolve($source, $id);
        $rule = $session['rule'];
        // Publishing may attach lessons to existing legacy sessions. Never replace
        // those sessions' individual rules with the bulk defaults.
        $existing = $enable && $source === 'kbm' && $rule;
        // configure() clears staff overrides. Never do that implicitly on a schedule save,
        // or renew a stale public grant when a plan attaches to an existing session.
        if ($existing && ($session['staffOnly'] || $session['stale'])) {
            return;
        }
        abort_if($session['staffOnly'], 409, 'Waktu presensi diubah petugas. Periksa pengaturan presensi acara terlebih dahulu.');
        if (!$existing && $request->has('policy_revision')) {
            $data = $request->validate(['policy_revision'=>'required|integer|min:0'] + EventPolicy::fields());
            abort_if((int) $data['policy_revision'] !== (int) ($rule?->revision ?? 0), 409, 'Aturan berubah. Muat ulang kalender.');
            $data = $this->policy->validateTargets($data);
        } elseif ($rule || $enable) {
            $data = ['enabled'=>$rule?->enabled ?? true, 'early'=>$rule?->early ?? 30,
                'late'=>$rule?->late ?? 15, 'after_end'=>$rule?->after_end ?? 0, 'methods'=>$session['methods']];
        } else {
            return;
        }
        $this->desk->configure($session, $data + ['version'=>$session['version']], $this->actor($request)->id);
    }

    public function replaceTeacher(Request $request)
    {
        $day = $request->validate(['day' => 'required|date_format:Y-m-d'])['day'];
        $this->duties->store($this->scoped($request, $request->only('assignment_id', 'teacher')));
        return $this->saved($day);
    }

    public function revise(Request $request)
    {
        DB::transaction(function () use ($request) {
            $lesson = $request->validate(['lesson'=>'required|uuid'])['lesson'];
            $id = DB::table('kbm_lessons')->where('id', $lesson)->lockForUpdate()->value('session_id');
            if ($id && !$request->has('policy_revision')) {
                $this->checkCurrent('kbm', (string) $id);
            }
            $this->revisions->store($this->scoped($request, $request->only('lesson', 'date', 'version', 'start_time', 'reason')));
            $this->syncPolicy($request, 'kbm', (string) $id, false);
        }, 3);
        return $this->saved($request->input('date'));
    }

    public function generateMonth(Request $request, KbmPlanner $planner)
    {
        $request->validate(['month' => 'required|date_format:Y-m', 'rooms' => 'sometimes|array|max:60', 'rooms.*' => 'array:name,capacity',
            'pins' => 'sometimes|array', 'room_locks' => 'sometimes|array', 'times' => 'sometimes|array',
            'advanced' => 'sometimes|accepted', 'weekdays' => 'required_with:advanced|array']);
        $fields = $request->only('month', 'copy_from', 'mode', 'weekdays', 'start_time', 'minutes', 'capacity', 'groups', 'excluded_dates');
        foreach (['pins', 'room_locks', 'times'] as $key) {
            if ($request->has($key)) {
                $fields[$key] = array_filter($request->input($key), fn ($v) => $v !== null && $v !== '');
            }
        }
        if ($request->has('rooms')) {
            $fields['rooms'] = array_values(array_filter($request->input('rooms'), fn ($r) => isset($r['name']) || isset($r['capacity'])));
        }
        if ($request->has('advanced')) {
            $fields['excluded_dates'] ??= [];
        }
        $plan = $this->periods->generate($this->scoped($request, $fields), $planner)['data'];
        return to_route('desk.calendar', ['month' => $fields['month'], 'plan' => $plan['id']])->withFragment('preview');
    }

    public function publishMonth(Request $request, string $id, KbmPlanner $planner)
    {
        $month = $request->validate(['month' => 'required|date_format:Y-m'])['month'];
        $plan = $this->periods->index($this->scoped($request, compact('id')))->getData(true)['data'];
        $first = CarbonImmutable::parse($month.'-01', 'Asia/Jakarta');
        abort_unless($plan['period']['from'] === $first->toDateString() && $plan['period']['to'] === $first->endOfMonth()->toDateString(),
            409, 'Rencana tidak sesuai dengan bulan yang dipilih.');
        DB::transaction(function () use ($request, $id, $planner) {
            $this->periods->publish($request, $id, $planner);
            foreach (DB::table('kbm_lessons')->where('plan_id', $id)->pluck('session_id') as $sessionId) {
                $this->syncPolicy($request, 'kbm', (string) $sessionId, true);
            }
        }, 3);
        return to_route('desk.calendar', compact('month'))->with('success', 'Jadwal diterbitkan.');
    }
}
