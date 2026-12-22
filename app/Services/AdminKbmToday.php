<?php

namespace App\Services;

use App\Models\Siswa;
use App\Models\TeacherScheduleRequest;
use App\Models\TeacherScheduleSession;
use Illuminate\Support\Facades\DB;

final class AdminKbmToday
{
    public function summary(): array
    {
        $now = now('Asia/Jakarta');
        // Match AcademicMonitor: legacy sessions need a main teacher to appear in KBM.
        $sessions = TeacherScheduleSession::query()
            ->leftJoin('kbm_lessons as lesson', 'lesson.session_id', '=', 'teacher_schedule_sessions.id')
            ->where('session_date', $now->toDateString())
            ->where('status', 'scheduled')
            ->whereHas('period', fn ($q) => $q->where('status', 'published'))
            ->where(fn ($q) => $q->whereNotNull('lesson.id')->orWhere(fn ($legacy) => $legacy
                ->whereIn('rombel', ['smp', 'sma'])
                ->whereHas('assignments', fn ($a) => $a->where('role', 'main')->where('confirmation_status', '!=', 'declined'))))
            ->select(['teacher_schedule_sessions.id', 'rombel', 'end_time'])
            ->selectRaw('lesson.targets IS NOT NULL AS journal_required')
            ->selectSub(DB::table('kbm_journals')->selectRaw('1')->whereColumn('lesson_id', 'lesson.id')
                ->where('role', 'guru')->where('owner_type', 'user')->limit(1), 'has_journal')
            ->with(['assignments' => fn ($q) => $q->where('confirmation_status', '!=', 'declined')
                ->select('session_id', 'teacher_profile_id', 'role', 'confirmation_status')])
            ->get()->filter(fn ($session) => KbmGroups::grades($session->rombel));

        $assignments = $sessions->flatMap(fn ($session) => $session->assignments);
        $grades = $sessions->flatMap(fn ($session) => KbmGroups::grades($session->rombel))->unique();

        return [
            'month' => $now->format('Y-m'),
            'sessions' => $sessions->count(),
            'teachers' => $assignments->pluck('teacher_profile_id')->unique()->count(),
            'pending' => $assignments->where('confirmation_status', 'pending')->count(),
            // Grade membership only, never presented as individual session attendance.
            'students' => $grades->isEmpty() ? null : Siswa::active()->whereIn('school_grade', $grades)->count(),
            'vacant' => $sessions->filter(fn ($s) => ! $s->assignments->contains('role', 'main'))->count(),
            'missing' => $sessions->filter(fn ($s) => $s->journal_required && ! $s->has_journal
                && KbmPlanner::clock($s->end_time) <= $now->toTimeString())->count(),
            // The substitution inbox spans all dates, including upcoming sessions.
            'requests' => TeacherScheduleRequest::where('status', TeacherScheduleRequest::STATUS_PENDING)->count(),
        ];
    }
}
