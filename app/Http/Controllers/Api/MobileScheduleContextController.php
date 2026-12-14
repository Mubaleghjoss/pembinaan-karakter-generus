<?php

namespace App\Http\Controllers\Api;

use App\Models\{AttendanceSchedule, Presensi, ScheduleReminder, TeacherScheduleSession};
use App\Services\{MobileAccount, MobileDomainEvents, MobileNotificationService};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\{DB, Schema};

/** Timing only. Never accept an actor, occurrence, assignment or destination from the client. */
final class MobileScheduleContextController
{
    public function __invoke(Request $request, string $type, string $id, MobileNotificationService $inbox, MobileDomainEvents $events): JsonResponse
    {
        $actor = MobileAccount::from($request);
        abort_unless((string) (int) $id === $id && $inbox->ready() && Schema::hasTable('mobile_domain_events'), 404);
        $kinds = match ($type) {
            'attendance_record' => ['presence'],
            'attendance_schedule' => ['schedule.publish', 'schedule.edit', 'absence', 'clock.tomorrow', 'clock.soon', 'clock.open', 'clock.missing'],
            'teaching_period' => ['teaching'],
            'rpp' => ['rpp'],
            default => [],
        };
        $query = DB::table(MobileNotificationService::INBOX.' as i')
            ->join('mobile_domain_events as e', 'i.event_hash', '=', 'e.event_hash')
            ->where('i.account_role', $actor->role)->where('i.account_id', $actor->id)
            ->whereNull('i.deleted_at')->whereIn('e.kind', $kinds)
            ->where('e.subject', $type === 'attendance_record' ? $actor->id : (int) $id)
            ->where(fn ($q) => $q->whereNull('e.expires_at')->orWhere('e.expires_at', '>', now()))
            ->select('i.account_role', 'i.account_id', 'i.category', 'e.kind', 'e.subject', 'e.revision', 'e.expires_at')
            ->orderByDesc('i.id');
        foreach ($query->lazy(20) as $event) {
            // Reuse the very same expiry, revision, membership and audience checks as the inbox.
            if ($events->target($event, $event) !== ['type' => $type, 'id' => (int) $id]) continue;
            $detail = match ($type) {
                'attendance_record' => $this->presence($actor, (int) $id),
                'attendance_schedule' => $this->schedule((int) $id),
                'teaching_period' => $this->teaching($actor, (int) $id, $event->revision),
                'rpp' => $this->lesson($actor, (int) $id),
            };
            return response()->json(['data' => ['type' => $type, 'id' => (int) $id, 'detail' => $detail]])
                ->header('Cache-Control', 'private, no-store');
        }
        abort(404);
    }

    private function presence(MobileAccount $actor, int $id): string
    {
        abort_unless($actor->role === 'ortu', 404);
        $row = Presensi::where('siswa_id', $actor->id)->whereDate('tanggal', today())
            ->whereIn('status', ['hadir', 'terlambat'])->findOrFail($id);
        return ucfirst($row->status).' · '.$row->tanggal->format('d/m/Y')
            .($row->jam_masuk ? ' · Masuk '.$row->jam_masuk->format('H:i') : '');
    }

    private function schedule(int $id): string
    {
        $row = AttendanceSchedule::where('is_active', true)->findOrFail($id);
        $days = ['monday' => 'Sen', 'tuesday' => 'Sel', 'wednesday' => 'Rab', 'thursday' => 'Kam',
            'friday' => 'Jum', 'saturday' => 'Sab', 'sunday' => 'Min'];
        $repeat = empty($row->days) ? 'Setiap hari' : implode(', ', array_intersect_key($days, array_flip($row->days)));
        return $row->name."\n".$repeat.' · '.$row->open_time->format('H:i').' – '.$row->close_time->format('H:i')
            .($row->late_threshold ? ' · Batas tepat waktu '.$row->late_threshold->format('H:i') : '')
            .($row->start_date ? "\nMulai ".$row->start_date->format('d/m/Y') : '')
            .($row->end_date ? ' sampai '.$row->end_date->format('d/m/Y') : '');
    }

    private function teaching(MobileAccount $actor, int $id, string $revision): string
    {
        abort_unless($actor->role === 'staff', 404);
        $row = TeacherScheduleSession::where('period_id', $id)->where('status', 'scheduled')
            ->whereDate('session_date', '>=', today())
            ->whereHas('period', fn ($q) => $q->where('status', 'published')->where('published_at', $revision))
            ->whereHas('assignments', fn ($q) => $q->whereIn('role', ['main', 'backup'])
                ->whereIn('confirmation_status', ['pending', 'confirmed'])
                ->whereHas('teacher', fn ($t) => $t->where('is_active', true)->where('user_id', $actor->id)))
            ->orderBy('session_date')->orderBy('start_time')->orderBy('id')->firstOrFail();
        return $row->session_date->format('d/m/Y').' · '.substr($row->start_time, 0, 5).' – '.substr($row->end_time, 0, 5);
    }

    private function lesson(MobileAccount $actor, int $id): string
    {
        abort_unless($actor->role === 'staff', 404);
        $row = ScheduleReminder::where('source_type', ScheduleReminder::SOURCE_MATERI_RPP)->where('source_id', $id)
            ->where('is_active', true)->whereDate('start_date', '>=', today())->where('journal_assignee_type', 'user')
            ->where('journal_assignee_user_id', $actor->id)->orderBy('start_date')->orderBy('start_time')->firstOrFail();
        return $row->start_date->format('d/m/Y').($row->start_time ? ' · '.$row->start_time->format('H:i') : '')
            .($row->end_time ? ' – '.$row->end_time->format('H:i') : '');
    }
}
