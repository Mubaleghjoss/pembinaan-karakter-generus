<?php

namespace App\Services;

use App\Models\{AttendanceSchedule, Karakter, Materi, Presensi, Siswa, SiswaKarakterChecklist as Work, User};
use App\Support\TugasPkgKarakterLuhurLink as Catalog;
use Illuminate\Support\Facades\{DB, Schema};

trait MobileDomainTiming
{
    private function dueMinute($at, $now): bool
    {
        return $at->betweenIncluded($now->copy()->subMinutes(5), $now);
    }

    public function tick(): void
    {
        if (!$this->ready()) {
            return;
        }
        $minute = now()->startOfMinute();
        if ($this->dueMinute(today(), $minute)) {
            foreach (Karakter::active()->availableOn(today())->whereDate('tanggal_mulai', today())
                ->where(fn ($q) => $q->whereNull('updated_at')->orWhere('updated_at', '<', today()))->lazyById() as $task) {
                $this->isolate(fn () => $this->task(null, $task));
            }
        }
        if ($this->dueMinute(today()->setTime(16, 0), $minute)) {
            foreach (Karakter::active()->availableOn(today())->whereDate('tanggal_selesai', today())->lazyById() as $task) {
                $this->isolate(fn () => $this->emit($this->withParents($this->outstanding($task->id)), 'deadline', $task->id,
                    $this->version($task), 'reminder', 'Batas waktu tugas hari ini', '/tasks', today()->endOfDay(), today()->toDateString()));
            }
        }
        foreach (AttendanceSchedule::where('is_active', true)->overlappingDateRange(today(), today()->addDays(2))->lazyById() as $schedule) {
            $this->isolate(fn () => $this->reminders($schedule));
        }
    }

    private function outstanding(int $task)
    {
        return $this->students()->whereNotIn('id', Work::where('karakter_id', $task)->whereDate('checked_at', today())->select('siswa_id'));
    }

    private function absences(User $user): int
    {
        if (!$user->isTeacher() || !$user->hasPamongMenuAccess('presensi') || !$user->hasPamongCrudPermission('presensi', 'view')) {
            return 0;
        }
        return Siswa::active()->whereIn('id', $user->getAssignedSiswaIds())->whereDoesntHave('presensi',
            fn ($q) => $q->whereDate('tanggal', today())->whereNotIn('status', ['alpha', 'tidak_hadir']))->count();
    }

    private function reminders(AttendanceSchedule $schedule): void
    {
        $now = now()->startOfMinute();
        foreach ([today(), today()->addDay()] as $day) {
            $open = $day->copy()->setTimeFromTimeString($schedule->open_time->format('H:i'));
            $close = $day->copy()->setTimeFromTimeString($schedule->close_time->format('H:i'));
            if (!$schedule->isOpen($open) || $close <= $open) {
                continue;
            }
            $date = $day->toDateString();
            foreach (['siswa' => $schedule->targetsSiswa(), 'staff' => $schedule->targetsPamong()] as $role => $targeted) {
                if (!$targeted) {
                    continue;
                }
                $audience = $role === 'staff' ? 'pamong' : 'siswa';
                if ($schedule->id !== AttendanceSchedule::getActiveSchedule($audience, $day)?->id) {
                    continue;
                }
                $revision = $this->version($schedule);
                if ($role === 'siswa' && $this->dueMinute($close->copy()->addMinute(), $now)) {
                    foreach (User::where('status', 'active')->whereHas('role', fn ($q) => $q->where('name', User::ROLE_TEACHER))->with(['role', 'pamongPermission'])->lazyById() as $user) {
                        if ($this->absences($user)) {
                            $this->emit([['staff', $user->id]], 'absence', $schedule->id, $revision, 'attendance',
                                'Ada siswa binaan tanpa catatan kehadiran', '/attendance', $day->copy()->endOfDay(), $date);
                        }
                    }
                }
                $half = $open->copy()->subMinutes(30);
                $last = $close->copy()->subMinutes(15);
                foreach ([
                    ['tomorrow', $open->copy()->subDay(), $half, 'Presensi besok'],
                    ['soon', $half, $open, 'Presensi segera dibuka'],
                    ['open', $open, $close, 'Presensi dibuka'],
                    ['missing', $last, $close, 'Presensi belum tercatat'],
                ] as [$stage, $at, $until, $title]) {
                    if ($this->dueMinute($at, $now) && $now->lt($until) && ($stage !== 'missing' || $last->gt($open))
                        && !($stage === 'open' && $last->gt($open) && $now->gte($last))
                        && !$schedule->updated_at?->startOfMinute()->gt($at)) {
                        $this->emit($this->attendanceAccounts($role, $date), 'clock.'.$stage,
                            $schedule->id, $revision, 'reminder', $title, '/attendance', $until, $date);
                    }
                }
            }
        }
    }

    /** Recheck delayed/quiet-hour pushes against current domain state. Other producers are independent. */
    public function mayDeliver(object $item): bool
    {
        $event = Schema::hasTable('mobile_domain_events')
            ? DB::table('mobile_domain_events')->where('event_hash', $item->event_hash)->first() : null;
        if (!$event) {
            // Legacy inbox rows have no producer column. Reserve our fixed body as a fallback marker.
            return ($item->body ?? null) !== self::BODY;
        }
        return config('fcm.events') && $this->eligible($item, $event);
    }

    /** A stored event is necessary but not sufficient: reapply its current audience and state. */
    public function target(object $item, object $event): ?array
    {
        [$category, $type] = match ($event->kind) {
            'task.publish', 'task.edit' => ['task', 'task'],
            'deadline' => ['reminder', 'task'],
            'submission' => ['submission', 'submission'],
            'verified', 'undo' => ['verification', 'verification'],
            'schedule.publish', 'schedule.edit', 'absence' => ['attendance', 'attendance_schedule'],
            'clock.tomorrow', 'clock.soon', 'clock.open', 'clock.missing' => ['reminder', 'attendance_schedule'],
            'presence' => ['attendance', 'attendance_record'],
            'coverage' => ['achievement', 'achievement'],
            'streak.attendance', 'streak.character' => ['achievement', 'streak'],
            'material', 'rpp' => ['material', $event->kind],
            'teaching' => ['material', 'teaching_period'],
            default => [null, null],
        };
        if (!$type || $category !== $item->category || !$this->eligible($item, $event)) {
            return null;
        }
        $id = (int) match ($type) {
            'achievement' => $event->revision,
            'streak' => \App\Models\SiswaPoint::where('siswa_id', $event->subject)->value('id'),
            'attendance_record' => Presensi::where('siswa_id', $event->subject)->whereDate('tanggal', $event->revision)
                ->whereIn('status', ['hadir', 'terlambat'])->orderBy('id')->value('id'),
            default => $event->subject,
        };
        return $id > 0 ? compact('type', 'id') : null;
    }

    private function eligible(object $item, object $event): bool
    {
        if ($event->expires_at && now()->gte($event->expires_at)) {
            return false;
        }
        $id = $event->subject;
        $account = $item->account_id;
        $role = $item->account_role;
        $kind = $event->kind;
        if (str_starts_with($kind, 'task.') || $kind === 'deadline') {
            $task = Karakter::find($id);
            $eligible = $kind === 'deadline' ? $this->outstanding($id) : $this->students();
            if (!match ($role) {
                'siswa' => $eligible->whereKey($account)->exists(),
                'ortu' => $this->parents($eligible)->whereKey($account)->exists(),
                'staff' => $kind === 'task.publish' && $this->staffAudience('tracer_karakter', $account)->isNotEmpty(),
                default => false,
            }) {
                return false;
            }
            if ($kind === 'task.cancel') {
                return !$task?->is_active || !$task->isAvailable();
            }
            return $task?->is_active && $task->isAvailable() && $this->version($task) === $event->revision;
        }
        if (in_array($kind, ['submission', 'verified', 'undo'])) {
            $work = Work::with(['karakter', 'siswa'])->find($id);
            if (!$work?->checked_at || !$work->karakter || !$work->siswa?->canLogin()
                || ($role === 'ortu' && !$this->parents(Siswa::active())->whereKey($account)->exists())
                || ($role === 'staff' ? $kind !== 'submission' : $account != $work->siswa_id)
                || ($kind === 'submission' && $role === 'siswa')) {
                return false;
            }
            if ($kind === 'verified') {
                return (string) $work->verified_at === $event->revision;
            }
            if ($kind === 'submission' && (!$this->students()->whereKey($work->siswa_id)->exists() || !$work->karakter?->is_active)) {
                return false;
            }
            return !$work->verified_at && ($role !== 'staff' || (($user = User::find($account)) && $this->reviewer($user, $work->siswa)));
        }
        if ($kind === 'coverage') {
            return $role !== 'staff' && $account == $id && ctype_digit($event->revision)
                && ($role !== 'ortu' || $this->parents(Siswa::active())->whereKey($account)->exists())
                && \App\Models\KarakterLuhur::whereKey($event->revision)->whereBetween('nomor', [Catalog::FIRST_NUMBER, Catalog::LAST_NUMBER])->exists()
                && $this->coverage($id, $event->revision)->exists();
        }
        if ($kind === 'presence') {
            return $role === 'ortu' && $account == $id && $event->revision === today()->toDateString()
                && $this->parents(Siswa::active())->whereKey($id)->exists()
                && Presensi::where('siswa_id', $id)->whereDate('tanggal', today())->whereIn('status', ['hadir', 'terlambat'])->exists();
        }
        if (in_array($kind, ['material', 'rpp'])) {
            $item = Materi::find($id);
            if (!$item?->is_active || ($item->rpp_is_enabled && !$item->isRppPublished()) || $this->version($item) !== $event->revision) {
                return false;
            }
            if ($kind === 'rpp') {
                return $role === 'staff' && $item->hasRpp() && $this->rpp($item)->where('journal_assignee_user_id', $account)->exists();
            }
            return match ($role) {
                'siswa' => Siswa::active()->whereKey($account)->exists(),
                'ortu' => !$item->rpp_is_enabled && $this->parents(Siswa::active())->whereKey($account)->exists(),
                'staff' => !$item->rpp_is_enabled && $this->staffAudience('materi', $account)->isNotEmpty(),
                default => false,
            };
        }
        if ($kind === 'teaching') {
            return $role === 'staff' && $this->assignments($id)->whereIn('confirmation_status', ['pending', 'confirmed'])
                ->whereHas('teacher', fn ($q) => $q->where('user_id', $account))
                ->whereHas('session.period', fn ($q) => $q->where('published_at', $event->revision))->exists();
        }
        if (in_array($kind, ['streak.attendance', 'streak.character'], true)) {
            $metric = substr($kind, 7);
            return $role === 'siswa' && $account == $id && preg_match('/\A(7|30):(\d{4}-\d{2}-\d{2})\z/', $event->revision, $matches)
                && \App\Models\SiswaPoint::where('siswa_id', $id)->where($metric.'_streak', (int) $matches[1])
                    ->whereDate('last_'.$metric.'_date', $matches[2])->exists();
        }
        $schedule = AttendanceSchedule::find($id);
        $side = $role === 'ortu' ? 'siswa' : $role;
        if ($role === 'ortu' && !$this->parents(Siswa::active())->whereKey($account)->exists()) {
            return false;
        }
        if ($kind === 'schedule.cancel') {
            return !in_array($side, $this->sides($schedule)) && $this->attendanceAudience($side)->whereKey($account)->exists();
        }
        if (!$schedule?->is_active || $this->version($schedule) !== $event->revision) {
            return false;
        }
        if ($kind === 'absence') {
            return $role === 'staff' && AttendanceSchedule::getActiveSchedule('siswa', today())?->id == $id
                && ($user = User::find($account)) && $user->isActive() && $this->absences($user) > 0;
        }
        $on = null;
        if (str_starts_with($kind, 'clock.')) {
            // Cutoffs, unlike enqueue times, remain anchored to the occurrence across midnight.
            $on = \Carbon\Carbon::parse($event->expires_at)->addMinutes($kind === 'clock.tomorrow' ? 30 : 0)->toDateString();
            if (AttendanceSchedule::getActiveSchedule($role === 'staff' ? 'pamong' : 'siswa', $on)?->id != $id) {
                return false;
            }
        }
        return in_array($side, $this->sides($schedule)) && $this->attendanceAudience($side, $on)->whereKey($account)->exists();
    }
}
