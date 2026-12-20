<?php

namespace App\Services;

use App\Models\{AttendanceSchedule, Karakter, KarakterLuhur, Materi, Presensi, ScheduleReminder, Siswa, SiswaKarakterChecklist as Work, SiswaPoint, TeacherScheduleAssignment, TeacherSchedulePeriod, User};
use App\Support\TugasPkgKarakterLuhurLink as Catalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\{DB, Log, Schema};

/** Capture originals synchronously; resolve final state and audiences only after commit. */
final class MobileDomainEvents
{
    private const BODY = 'Buka aplikasi untuk melihat informasi terbaru.';

    public const MODELS = [Karakter::class, Work::class, AttendanceSchedule::class, Presensi::class,
        Materi::class, TeacherSchedulePeriod::class, SiswaPoint::class];

    public function __construct(private MobileNotificationService $inbox) {}

    public function created(Model $row): void { $this->capture($row, 'created'); }
    public function updated(Model $row): void { $this->capture($row, 'updated'); }
    public function deleted(Model $row): void
    {
        if ($row instanceof Karakter || $row instanceof AttendanceSchedule) {
            $this->capture($row, 'deleted');
        }
    }

    private function capture(Model $row, string $action): void
    {
        if (!config('fcm.events') || !config('fcm.inbox') || (app()->runningInConsole() && !app()->runningUnitTests())
            || request()->is('*/import', 'import') || (!app()->runningInConsole() && request()->isMethodSafe())) {
            return;
        }
        if ($action === 'updated' && !$row->wasChanged(match (true) {
            $row instanceof Work => ['verified_at'],
            $row instanceof Presensi => ['status'],
            $row instanceof SiswaPoint => ['attendance_streak', 'character_streak'],
            $row instanceof TeacherSchedulePeriod => ['status'],
            $row instanceof Materi => ['is_active', 'rpp_status', 'rpp_is_enabled'],
            default => $row->getFillable(),
        })) {
            return;
        }
        $snapshot = clone $row;
        DB::afterCommit(fn () => $this->isolate(function () use ($snapshot, $action) {
            if (!$this->ready()) {
                return;
            }
            $current = $snapshot::find($snapshot->id);
            if (($action === 'deleted') !== ($current === null)) {
                return;
            }
            $before = $action === 'created' ? null : $snapshot->newFromBuilder($snapshot->getRawOriginal());
            match (true) {
                $snapshot instanceof Karakter => $this->task($before, $current),
                $snapshot instanceof AttendanceSchedule => $this->schedule($before, $current),
                $snapshot instanceof Work => $this->work($before, $current),
                $snapshot instanceof Presensi => $this->presence($current),
                $snapshot instanceof Materi => $this->material($before, $current),
                $snapshot instanceof TeacherSchedulePeriod => $this->teachers($current),
                $snapshot instanceof SiswaPoint => $this->streak($before, $current),
            };
        }));
    }

    private function ready(): bool
    {
        return config('fcm.events') && $this->inbox->ready() && Schema::hasTable('mobile_domain_events');
    }

    private function isolate(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            Log::warning('Mobile domain notification failed', ['exception' => $e::class]);
        }
    }

    private function emit(iterable $accounts, string $kind, int $subject, string $revision, string $category,
        string $title, string $route, $until = null, ?string $occurrence = null): void
    {
        if ($until && now()->gte($until)) {
            return;
        }
        $key = 'domain:'.$kind.':'.$subject.':'.($occurrence ?? $revision);
        $hash = hash('sha256', $key);
        $inserted = DB::table('mobile_domain_events')->insertOrIgnore(compact('kind', 'subject', 'revision') + [
            'event_hash' => $hash, 'expires_at' => $until,
        ]);
        // Never attach a later revision to an earlier occurrence's delivery policy.
        if (!$inserted && !DB::table('mobile_domain_events')->where('event_hash', $hash)->where('revision', $revision)->exists()) {
            return;
        }
        $this->inbox->enqueueMany($accounts, $key, $category, $title, self::BODY, $route);
    }

    private function version(Model $row): string
    {
        // Raw TIME columns must not gain today's date through Eloquent datetime casts.
        return hash('sha256', serialize(array_intersect_key($row->getRawOriginal(), array_flip([...$row->getFillable(), 'updated_at']))));
    }

    private function students()
    {
        return Siswa::where('is_active', true)->where(fn ($q) => $q->where('status', 'active')
            ->orWhere(fn ($a) => $a->where('status', 'graduated')->where('alumni_can_submit', true)));
    }

    private function accounts($query, string $role = 'siswa')
    {
        return $query->select('id')->lazyById(100)->map(fn ($row) => [$role, (int) $row->id]);
    }

    // Parent login resolves exactly one Siswa by username (password may be initialized at first login).
    private function parents($students)
    {
        return (clone $students)->where('status', 'active')->whereIn('ortu_username', Siswa::query()
            ->whereRaw("TRIM(ortu_username) <> ''")->groupBy('ortu_username')->havingRaw('COUNT(*) = 1')->select('ortu_username'));
    }

    private function withParents($students)
    {
        return $this->accounts(clone $students)->concat($this->accounts($this->parents($students), 'ortu'));
    }

    private function staffAudience(string $module, ?int $id = null)
    {
        $users = User::where('status', 'active')->when($id, fn ($q) => $q->whereKey($id))
            ->whereHas('role', fn ($q) => $q->where('is_active', true))->with(['role', 'pamongPermission']);
        if ($module === 'tracer_karakter') {
            $active = Siswa::active()->select('id');
            $users->where(function ($q) use ($active) {
                $q->whereHas('assignedStudents', fn ($a) => $a->whereIn('siswa_id', $active))
                    ->orWhereIn('id', DB::table('kelompok_binaan as k')->join('kelompok_binaan_anggota as m', 'm.kelompok_binaan_id', '=', 'k.id')
                        ->whereNull('k.archived_at')->whereIn('m.siswa_id', $active)->select('k.pamong_id'));
            });
        }
        return $users->lazyById(100)->filter(fn (User $u) => $u->hasPamongMenuAccess($module)
            && ($module === 'tracer_karakter' ? $u->isTeacher()
                : ($u->isAdmin() || $u->usesPamongPermissionSystem()) && $u->hasPamongCrudPermission('materi', 'view')))
            ->map(fn ($u) => ['staff', $u->id]);
    }

    private function task(?Karakter $old, ?Karakter $task): void
    {
        $was = $old?->is_active && $old->isAvailable();
        $live = $task?->is_active && $task->isAvailable();
        if (!$was && !$live) {
            return;
        }
        $row = $task ?? $old;
        $kind = !$live ? 'task.cancel' : ($was ? 'task.edit' : 'task.publish');
        $targets = $this->withParents($this->students());
        if ($kind === 'task.publish') {
            $targets = $targets->concat($this->staffAudience('tracer_karakter'));
        }
        $this->emit($targets, $kind, $row->id, $this->version($row), 'task',
            !$live ? 'Tugas dibatalkan' : ($was ? 'Tugas diperbarui' : 'Tugas baru tersedia'), '/tasks',
            $live ? $task->tanggal_selesai?->endOfDay() : null);
    }

    private function family(int $id): array { return [['siswa', $id], ['ortu', $id]]; }

    private function reviewer(User $user, Siswa $student): bool
    {
        if (!$user->hasPamongMenuAccess('tracer_karakter') || !KelompokBinaanReview::canReview($user, $student->id)) {
            return false;
        }
        if (!$student->isGraduated()) {
            return true;
        }
        $assigned = $student->alumniReviewer;
        return $user->isAdmin() && (!$assigned?->isActive() || !$assigned->isAdmin() || $assigned->is($user));
    }

    private function work(?Work $old, Work $row): void
    {
        $student = $row->siswa;
        if (!$student || !$row->checked_at || ($old && (bool) $old->verified_at === (bool) $row->verified_at)) {
            return;
        }
        if (!$old && !$row->verified_at) {
            if (!$this->students()->whereKey($student->id)->exists() || !Karakter::active()->availableOn($row->checked_at)->whereKey($row->karakter_id)->exists()) {
                return;
            }
            $targets = User::where('status', 'active')->with(['role', 'pamongPermission'])->lazyById()
                ->filter(fn ($u) => $this->reviewer($u, $student))->map(fn ($u) => ['staff', $u->id])
                ->concat([['ortu', $student->id]]);
            $this->emit($targets, 'submission', $row->id, 'pending', 'submission', 'Pengajuan tugas baru', '/tasks');
            return;
        }
        $family = $this->family($student->id);
        $this->emit($family, $row->verified_at ? 'verified' : 'undo', $row->id,
            (string) ($row->verified_at ?? $old->verified_at), 'verification',
            $row->verified_at ? 'Tugas telah diverifikasi' : 'Verifikasi tugas dibatalkan', '/tasks');
        if ($row->verified_at && $this->firstCoverage($row)) {
            $this->emit($family, 'coverage', $student->id, (string) $row->karakter_luhur_snapshot_id,
                'achievement', 'Capaian karakter luhur baru', '/achievements');
        }
    }

    private function coverage(int $student, int $character, ?int $exclude = null)
    {
        // Match PencapaianPkgController's canonical verified row per task/work day.
        $daily = Work::where('siswa_id', $student)->whereNotNull('checked_at')->whereNotNull('verified_at')
            ->when($exclude, fn ($q) => $q->whereKeyNot($exclude))
            ->selectRaw('MIN(id)')->groupBy('karakter_id')->groupByRaw('DATE(checked_at)');
        return Work::whereIn('id', $daily)->where('karakter_luhur_snapshot_id', $character);
    }

    private function firstCoverage(Work $row): bool
    {
        $character = $row->karakter_luhur_snapshot_id;
        return $character && KarakterLuhur::whereKey($character)->whereBetween('nomor', [Catalog::FIRST_NUMBER, Catalog::LAST_NUMBER])->exists()
            && $this->coverage($row->siswa_id, $character)->whereKey($row->id)->exists()
            && !$this->coverage($row->siswa_id, $character, $row->id)->exists();
    }

    private function sides(?AttendanceSchedule $schedule): array
    {
        if (!$schedule?->is_active || $schedule->open_time->format('H:i:s') >= $schedule->close_time->format('H:i:s')
            || !$schedule->nextOccurrence(now()->format('H:i:s') >= $schedule->close_time->format('H:i:s') ? today()->addDay() : today())) {
            return [];
        }
        return array_keys(array_filter(['siswa' => $schedule->targetsSiswa(), 'staff' => $schedule->targetsPamong()]));
    }

    private function attendanceAudience(string $role, ?string $missingOn = null)
    {
        $query = $role === 'staff' ? User::where('status', 'active')->whereHas('role', fn ($q) => $q->whereIn('name', User::attendanceRoleNames())) : Siswa::active();
        if ($missingOn) {
            $query->whereDoesntHave($role === 'staff' ? 'pamongPresensi' : 'presensi', fn ($q) => $q->whereDate('tanggal', $missingOn));
        }
        return $query;
    }

    private function attendanceAccounts(string $side, ?string $on = null)
    {
        $query = $this->attendanceAudience($side, $on);
        return $side === 'siswa' ? $this->withParents($query) : $this->accounts($query, 'staff');
    }

    private function schedule(?AttendanceSchedule $old, ?AttendanceSchedule $schedule): void
    {
        $before = $this->sides($old);
        $after = $this->sides($schedule);
        $row = $schedule ?? $old;
        foreach (array_unique(array_merge($before, $after)) as $side) {
            $cancel = !in_array($side, $after);
            $edit = in_array($side, $before);
            $this->emit($this->attendanceAccounts($side),
                $cancel ? 'schedule.cancel' : ($edit ? 'schedule.edit' : 'schedule.publish'), $row->id,
                $this->version($row), 'attendance', $cancel ? 'Jadwal presensi dibatalkan' : ($edit ? 'Jadwal presensi diperbarui' : 'Jadwal presensi baru'), '/attendance');
        }
    }

    private function presence(Presensi $row): void
    {
        if ($row->tanggal?->isToday() && in_array($row->status, ['hadir', 'terlambat']) && Siswa::active()->whereKey($row->siswa_id)->exists()) {
            $this->emit([['ortu', $row->siswa_id]], 'presence', $row->siswa_id, today()->toDateString(), 'attendance', 'Kehadiran tercatat', '/attendance', today()->endOfDay());
        }
    }

    private function streak(?SiswaPoint $old, SiswaPoint $points): void
    {
        foreach (['attendance', 'character'] as $type) {
            $days = $points->{$type.'_streak'};
            if (in_array($days, [7, 30], true) && $old?->{$type.'_streak'} === $days - 1 && $points->{'last_'.$type.'_date'}?->isToday()) {
                $this->emit([['siswa', $points->siswa_id]], 'streak.'.$type, $points->siswa_id, $days.':'.today()->toDateString(), 'achievement', "Streak $days hari tercapai", '/achievements');
            }
        }
    }

    private function rpp(Materi $item)
    {
        return ScheduleReminder::where('source_type', ScheduleReminder::SOURCE_MATERI_RPP)->where('source_id', $item->id)
            ->where('is_active', true)->whereDate('start_date', '>=', today())->where('journal_assignee_type', 'user')
            ->whereNotNull('journal_assignee_user_id')->select('journal_assignee_user_id');
    }

    private function material(?Materi $old, Materi $item): void
    {
        if (!$item->is_active || ($item->rpp_is_enabled && !$item->isRppPublished())) {
            return;
        }
        $revision = $this->version($item);
        if (!$old?->is_active || ($old->rpp_is_enabled && !$old->isRppPublished())) {
            $targets = $item->rpp_is_enabled ? $this->accounts(Siswa::active())
                : $this->withParents(Siswa::active())->concat($this->staffAudience('materi'));
            $this->emit($targets, 'material', $item->id, $revision, 'material', 'Materi baru tersedia', '/materials');
        }
        if ($item->hasRpp() && $item->isRppPublished()) {
            $this->emit($this->accounts(User::whereIn('id', $this->rpp($item)), 'staff'), 'rpp', $item->id, $revision, 'material', 'Jadwal RPP diterbitkan', '/materials');
        }
    }

    private function assignments(int $period)
    {
        return TeacherScheduleAssignment::where('source', '!=', 'kbm')
            ->whereHas('teacher', fn ($q) => $q->where('is_active', true))
            ->whereIn('role', ['main', 'backup'])->whereHas('session', fn ($q) => $q->where('period_id', $period)
                ->where('status', 'scheduled')->whereDate('session_date', '>=', today())
                ->whereHas('period', fn ($p) => $p->where('status', 'published')));
    }

    use MobileDomainTiming;

    private function teachers(TeacherSchedulePeriod $period): void
    {
        if ($period->status === 'published') {
            $targets = $this->assignments($period->id)->with('teacher')->lazyById()->filter(fn ($a) => $a->teacher?->user_id)
                ->map(fn ($a) => ['staff', $a->teacher->user_id]);
            $this->emit($targets, 'teaching', $period->id, (string) $period->published_at, 'material', 'Jadwal mengajar diterbitkan', '/notifications');
        }
    }
}
