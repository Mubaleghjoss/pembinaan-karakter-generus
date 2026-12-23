<?php

namespace App\Services;

use App\Models\ScheduleReminder;
use App\Models\Siswa;
use App\Models\TeacherProfile;
use App\Models\TeacherScheduleSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class AdminDeskHome
{
    public function summary(): array
    {
        $now = CarbonImmutable::now('Asia/Jakarta');
        $today = $now->toDateString();
        $next = $now->startOfMonth()->addMonth();
        $published = TeacherScheduleSession::where('status', 'scheduled')
            ->whereHas('period', fn ($q) => $q->where('status', 'published'));
        $nextSessions = (clone $published)->inSessionDays($next->toDateString(), $next->endOfMonth()->toDateString());
        $declined = (clone $published)->where('session_date', '>=', $today)
            ->whereHas('assignments', fn ($q) => $q->where('confirmation_status', 'declined'))
            ->selectRaw('COUNT(*) as total, MIN(session_date) as first_day')->first();

        // Match the incomplete filter in EloquentSiswaRepository, without loading profiles.
        $incomplete = Siswa::active()->where(function ($q) {
            $q->whereNull('tanggal_lahir')->orWhereNull('school_grade');
            foreach (['nama', Siswa::hasKelompokColumn() ? 'kelompok' : 'alamat', 'phone', 'phone_wali', 'foto_path'] as $field) {
                $q->orWhereNull($field)->orWhere($field, '');
            }
        })->count();

        $activities = DB::table('kbm_activities')->whereNull('cancelled_at')->where('date', '>=', $today)
            ->orderBy('date')->orderBy('start_time')->limit(4)->get(['date', 'title', 'start_time'])
            ->map(fn ($row) => ['date' => CarbonImmutable::parse($row->date.' '.$row->start_time, 'Asia/Jakarta'), 'title' => $row->title]);
        $sessions = (clone $published)->where('session_date', '>=', $today)
            ->orderBy('session_date')->orderBy('start_time')->limit(4)->get(['session_date', 'rombel'])
            ->map(fn ($s) => ['date' => $s->session_date, 'title' => 'KBM '.strtoupper($s->rombel)]);
        $events = ScheduleReminder::active()->where('start_date', '>=', $today)
            ->orderBy('start_date')->orderBy('start_time')->limit(4)->get(['start_date', 'title'])
            ->map(fn ($event) => ['date' => $event->start_date, 'title' => $event->title]);

        return [
            'declined' => (int) $declined->total,
            'declinedMonth' => substr($declined->first_day ?? $today, 0, 7),
            'declinedDate' => substr($declined->first_day ?? $today, 0, 10),
            'incomplete' => $incomplete,
            'next' => $next->format('Y-m'),
            'hasSchedule' => $nextSessions->exists(),
            'unscheduled' => TeacherProfile::eligible()->whereDoesntHave('assignments', fn ($q) => $q
                ->where('confirmation_status', '!=', 'declined')->whereIn('session_id', $nextSessions->select('id')))->count(),
            'upcoming' => $sessions->concat($events)->concat($activities)->sortBy('date')->take(4),
        ];
    }
}
