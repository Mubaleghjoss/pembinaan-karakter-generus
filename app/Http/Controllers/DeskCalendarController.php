<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\KbmController;
use App\Http\Controllers\DeskCalendar\{Activities, AdminSession, Duties, Periods, Revisions};
use App\Models\ScheduleReminder;
use App\Models\TeacherProfile;
use App\Models\TeacherScheduleSession;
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
            'agenda' => 'Agenda', 'holiday' => 'Libur', 'declined' => 'Guru berhalangan'];
        $input = $request->validate([
            'month' => 'sometimes|date_format:Y-m', 'date' => 'sometimes|date_format:Y-m-d',
            'type' => 'nullable|string|in:'.implode(',', array_keys($types)), 'q' => 'nullable|string|max:80',
            'plan' => 'sometimes|uuid', 'page' => 'sometimes|integer|between:1,100000',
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
        $days = [];
        for ($d = $first; $d->toDateString() <= $last; $d = $d->addDay()) {
            $day = $d->toDateString();
            $days[$day] = collect($events[$day] ?? [])->sortBy('time')->values();
        }
        $revisions = $date && $supported ? collect($this->revisions->index($scope)->getData(true)['data']['records'])->keyBy('lesson') : collect();
        $duties = $date && $supported ? collect($this->duties->index($scope)->getData(true)['data'])->where('date', $date) : [];
        $filters = $request->only('type', 'q');
        $context = $filters + $request->only('plan', 'page') + compact('month');
        $nights = TeacherProfile::NIGHTS;
        $grades = KbmTargets::GRADES;
        return response()->view('desk.calendar.index', compact('first', 'month', 'today', 'date', 'days', 'types', 'filters', 'context',
            'supported', 'plans', 'plan', 'monthly', 'excluded', 'revisions', 'duties', 'history', 'nights', 'grades'));
    }

    private function saved(string $day)
    {
        return to_route('desk.calendar', ['month' => substr($day, 0, 7), 'date' => $day])->with('success', 'Perubahan tersimpan.');
    }

    public function createActivity(Request $request)
    {
        return $this->saved($this->activities->store($request)->getData(true)['data']['date']);
    }

    public function updateActivity(Request $request, string $id)
    {
        return $this->saved($this->activities->update($request, $id)->getData(true)['data']['date']);
    }

    public function replaceTeacher(Request $request)
    {
        $day = $request->validate(['day' => 'required|date_format:Y-m-d'])['day'];
        $this->duties->store($this->scoped($request, $request->only('assignment_id', 'teacher')));
        return $this->saved($day);
    }

    public function revise(Request $request)
    {
        $this->revisions->store($this->scoped($request, $request->only('lesson', 'date', 'version', 'start_time', 'reason')));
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
        $this->periods->publish($request, $id, $planner);
        return to_route('desk.calendar', compact('month'))->with('success', 'Jadwal diterbitkan.');
    }
}
