<?php

namespace App\Http\Controllers\Api;

use App\Models\Siswa;
use App\Models\TeacherScheduleRequest;
use App\Models\TeacherScheduleSession;
use App\Models\User;
use App\Services\KbmGroups;
use App\Services\KbmPlanner;
use App\Services\MateriRppJournalWorkflowService;
use App\Services\MobileAccount;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class MobileKbmInboxController extends KbmController
{
    private const TZ = 'Asia/Jakarta';

    public function index(Request $request, CalendarController $calendar): JsonResponse
    {
        $actor = $this->actor($request);
        if ($actor instanceof User && ($actor->isGuru() || $actor->isAdmin())) {
            $role = $this->role($request);
        } else {
            $role = MobileAccount::from($request)->role;
            abort_unless($actor->isActive(), 403);
            if ($actor instanceof User) {
                abort_unless($actor->isTeacher() && !$actor->isLocked() && !$actor->must_change_password, 403);
                $role = 'teacher';
            }
        }
        $now = CarbonImmutable::now(self::TZ);
        $today = $now->toDateString();
        $month = $request->validate(['month' => 'sometimes|required|date_format:Y-m|starts_with:2026-12,2027-'])['month'] ?? $now->format('Y-m');
        $monitor = in_array($role, ['admin', 'guru'], true);
        $journal = $role !== 'ortu' && ($role !== 'teacher' || app(MateriRppJournalWorkflowService::class)->canUseStaffJournal($actor));

        // Calendar is the authority for grade membership, linked groups, audience and cancellations.
        // Never forward caller-supplied filters or non-KBM calendar data.
        $first = $now->subDay()->startOfDay();
        $last = $now->addDays(3)->endOfDay();
        $events = $calendar->scopedSchedules($actor, $first, $last);
        usort($events, fn (array $a, array $b) => [$a['start'], $a['title']] <=> [$b['start'], $b['title']]);
        $items = $ended = [];
        foreach ($events as $event) {
            if (!in_array($event['type'], ['kbm', 'pkg_monthly', 'extra_activity'], true)) {
                continue;
            }
            $start = CarbonImmutable::parse($event['start'], self::TZ);
            $end = CarbonImmutable::parse($event['end'], self::TZ);
            $date = $start->toDateString();
            $item = ['title' => $event['title'], 'date' => $date, 'start_time' => $start->format('H:i'),
                'end_time' => $end->format('H:i'), 'rombel' => $event['details']['rombel'] ?? null,
                'location' => $event['details']['location'] ?? null];
            if ($now >= $end) {
                if ($journal && $event['type'] === 'kbm') {
                    $ended[$event['id']] = $item + ['kind' => $date === $today ? 'journal' : 'h_plus_1'];
                }
                continue;
            }
            $kind = match (true) {
                $now >= $start => 'ongoing',
                $now >= $start->subHours(2) => 'two_hours',
                $date === $today => 'today',
                $date === $now->addDay()->toDateString() => 'h_minus_1',
                $date === $last->toDateString() => 'h_minus_3',
                default => null,
            };
            if ($kind) {
                $items[] = $item + ['kind' => $kind];
            }
        }
        if ($ended) {
            $items = array_merge($this->missingJournals($ended, $actor, $role, $first->toDateString(), $today), $items);
        }
        $data = ['today' => $today, 'reminders' => $items];
        if ($monitor) {
            $data += $this->monitor($actor, $month, $now);
        }
        return response()->json(['success' => true, 'role' => $role, 'data' => $data])
            ->header('Cache-Control', 'private, no-store');
    }

    private function published(string $first, string $last)
    {
        return TeacherScheduleSession::query()
            ->leftJoin('kbm_lessons as lesson', 'lesson.session_id', '=', 'teacher_schedule_sessions.id')
            ->inSessionDays($first, $last)->where('status', 'scheduled')
            ->whereHas('period', fn ($q) => $q->where('status', 'published'))
            ->select('teacher_schedule_sessions.id', 'session_date', 'start_time', 'end_time', 'rombel', 'lesson.id as uuid')
            ->selectRaw('lesson.targets IS NOT NULL AS journal_required')
            ->orderBy('session_date')->orderBy('start_time')->orderBy('rombel');
    }

    private function missingJournals(array $ended, User|Siswa $actor, string $role, string $first, string $last): array
    {
        // Only match exact published calendar slots. No entry content, including encrypted text, is needed.
        $sessions = $this->published($first, $last)->whereNotNull('lesson.targets')
            ->when($role === 'guru', fn ($q) => $q->whereHas('assignments', fn ($a) => $a
                ->where('teacher_profile_id', $actor->teacherProfile->id)->where('confirmation_status', '!=', 'declined')))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('kbm_journals')->whereColumn('lesson_id', 'lesson.id')
                ->where('role', $role)->where('owner_type', $actor instanceof Siswa ? 'siswa' : 'user')->where('owner_id', $actor->id))
            ->get();
        $missing = [];
        foreach ($sessions as $session) {
            $key = implode('-', ['kbm', $session->session_date->toDateString(), KbmPlanner::clock($session->start_time),
                KbmPlanner::clock($session->end_time), $session->rombel]);
            if (isset($ended[$key])) {
                $missing[$key] = $ended[$key];
            }
        }
        return array_values($missing);
    }

    private function monitor(User $actor, string $month, CarbonImmutable $now): array
    {
        $first = CarbonImmutable::parse($month.'-01', self::TZ);
        $profile = $actor->isGuru() ? $actor->teacherProfile->id : null;
        $own = fn ($q) => $q->where('teacher_profile_id', $profile)->where('confirmation_status', '!=', 'declined');
        $sessions = $this->published($first->toDateString(), $first->endOfMonth()->toDateString())
            ->where(fn ($q) => $q->whereNotNull('lesson.id')->orWhereIn('rombel', ['smp', 'sma']))
            ->when($profile, fn ($q) => $q->whereHas('assignments', $own)
                ->where(fn ($s) => $s->whereNotNull('lesson.id')->orWhereHas('assignments', fn ($a) => $a
                    ->where('role', 'main')->where('confirmation_status', '!=', 'declined'))))
            ->with(['assignments' => fn ($q) => $q->when($profile, $own)->with('teacher')
                ->when(!$profile, fn ($a) => $a->with(['requests' => fn ($r) => $r
                    ->where('request_type', TeacherScheduleRequest::TYPE_UNABLE)->latest('id')]))])
            ->get()->filter(fn ($s) => KbmGroups::grades($s->rombel));
        $ids = $sessions->pluck('uuid')->filter();
        $duties = DB::table('kbm_duties')->whereIn('lesson_id', $ids)
            ->when($profile, fn ($q) => $q->where('teacher_profile_id', $profile)->where('guru_id', $actor->id))
            ->get(['lesson_id', 'teacher_profile_id', 'checked_out'])->keyBy(fn ($d) => $d->lesson_id.':'.$d->teacher_profile_id);
        $journals = DB::table('kbm_journals')->whereIn('lesson_id', $ids)->where('role', 'guru')->where('owner_type', 'user')
            ->when($profile, fn ($q) => $q->where('owner_id', $actor->id))->get(['lesson_id', 'owner_id'])
            ->keyBy(fn ($j) => $j->lesson_id.':'.$j->owner_id);
        $empty = array_fill_keys(['assigned', 'main', 'backup', 'pending', 'confirmed', 'attended', 'checked_out', 'journals', 'overdue'], 0);
        $teachers = $overdue = $replacements = [];
        foreach ($sessions as $session) {
            $date = $session->session_date->toDateString();
            $start = KbmPlanner::clock($session->start_time);
            $ended = $date.' '.KbmPlanner::clock($session->end_time) <= $now->toDateTimeString();
            foreach ($session->assignments as $slot) {
                $teacher = $slot->teacher;
                $name = $teacher?->publicDisplayName() ?? '—';
                $detail = ['date' => $date, 'start_time' => substr($start, 0, 5), 'rombel' => $session->rombel,
                    'name' => $name, 'role' => $slot->role];
                if ($slot->confirmation_status === 'declined') {
                    if (!$profile && $date.' '.$start > $now->toDateTimeString()) {
                        $request = $slot->requests->firstWhere('teacher_profile_id', $slot->teacher_profile_id);
                        if (!$request || $request->status === TeacherScheduleRequest::STATUS_PENDING) {
                            $replacements[] = $detail;
                        }
                    }
                    continue;
                }
                if (!$session->uuid && !$profile && (!$session->mainAssignment() || $session->mainAssignment()->confirmation_status === 'declined')) {
                    continue;
                }
                $id = $slot->teacher_profile_id;
                $row = $teachers[$id] ?? ['name' => $name, 'limit' => $teacher?->monthly_limit] + $empty;
                $row['assigned']++;
                $row[$slot->role === 'main' ? 'main' : 'backup']++;
                $row[$slot->confirmation_status === 'confirmed' ? 'confirmed' : 'pending']++;
                $duty = $duties->get($session->uuid.':'.$id);
                $row['attended'] += (int) ($duty !== null);
                $row['checked_out'] += (int) ($duty?->checked_out !== null);
                if ($journals->has($session->uuid.':'.$teacher?->user_id)) {
                    $row['journals']++;
                } elseif ($ended && $session->journal_required) {
                    $row['overdue']++;
                    $overdue[] = $detail;
                }
                $teachers[$id] = $row;
            }
        }
        $totals = $empty;
        foreach ($empty as $key => $_) {
            $totals[$key] = array_sum(array_column($teachers, $key));
        }
        return ['month' => $month, 'totals' => $totals, 'teachers' => array_values($teachers), 'overdue' => $overdue]
            + ($profile ? [] : ['replacements' => $replacements]);
    }
}
