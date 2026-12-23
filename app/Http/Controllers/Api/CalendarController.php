<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceSchedule;
use App\Models\Karakter;
use App\Models\Presensi;
use App\Models\ScheduleReminder;
use App\Models\Siswa;
use App\Models\SiswaKarakterChecklist;
use App\Models\TeacherScheduleSession;
use App\Models\TracerKarakter;
use App\Models\User;
use App\Services\KbmGroups;
use App\Services\KbmPlanner;
use App\Services\KbmTargets;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class CalendarController extends Controller
{
    public function events(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start'],
        ]);

        $start = CarbonImmutable::createFromFormat('Y-m-d', $validated['start'])->startOfDay();
        $end = CarbonImmutable::createFromFormat('Y-m-d', $validated['end'])->endOfDay();

        if ($start->diffInDays($end) > 92) {
            throw ValidationException::withMessages([
                'end' => ['Rentang kalender maksimal 93 hari.'],
            ]);
        }

        [$actor, $scope] = $this->actorScope($request);
        $owner = $request->user();
        // Guru is never entitled to the staff-wide summaries or reminders.
        $events = $owner instanceof User && $owner->isGuru() ? [] : [
            ...$this->attendanceEvents($request, $start, $end),
            ...$this->pkgTaskEvents($request, $start, $end),
            ...$this->characterEvents($request, $start, $end),
            ...$this->scheduleEvents($request, $start, $end),
        ];
        $events = array_merge($events, $this->scopedSchedules($owner, $start, $end));
        usort($events, fn (array $left, array $right) => [$left['start'], $left['title']] <=> [$right['start'], $right['title']]);

        return response()->json([
            'success' => true,
            'data' => $events,
            'meta' => [
                'start' => $start->toDateString(),
                'end' => $end->toDateString(),
                'actor' => $actor,
                'scope' => $scope,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function attendanceEvents(
        Request $request,
        CarbonImmutable $start,
        CarbonImmutable $end,
    ): array {
        $actor = $request->user();

        if ($actor instanceof Siswa) {
            return Presensi::query()
                ->where('siswa_id', $actor->id)
                ->whereBetween('tanggal', [$start, $end])
                ->orderBy('tanggal')
                ->get()
                ->map(fn (Presensi $presensi) => [
                    'id' => 'presensi-'.$presensi->id,
                    'title' => 'Presensi: '.ucfirst($presensi->status),
                    'start' => $presensi->tanggal->toDateString(),
                    'end' => null,
                    'all_day' => true,
                    'type' => 'presensi',
                    'color' => $this->attendanceColor($presensi->status),
                    'details' => [
                        'status' => $presensi->status,
                        'jam_masuk' => $presensi->jam_masuk?->format('H:i'),
                        'jam_keluar' => $presensi->jam_keluar?->format('H:i'),
                    ],
                ])
                ->all();
        }

        if (! $actor instanceof User) {
            return [];
        }

        $siswaIds = $actor->isTeacher()
            ? $actor->getAssignedSiswaIds()
            : Siswa::query()->active()->pluck('id')->all();

        return Presensi::query()
            ->whereIn('siswa_id', $siswaIds ?: [0])
            ->whereBetween('tanggal', [$start, $end])
            ->selectRaw('tanggal, status, COUNT(*) as count')
            ->groupBy('tanggal', 'status')
            ->orderBy('tanggal')
            ->get()
            ->groupBy(fn ($row) => $row->tanggal->toDateString())
            ->map(function ($statuses, string $date): array {
                $counts = $statuses->pluck('count', 'status')->map(fn ($count) => (int) $count);
                $hadir = (int) ($counts['hadir'] ?? 0);
                $terlambat = (int) ($counts['terlambat'] ?? 0);
                $alpha = (int) ($counts['alpha'] ?? 0);

                return [
                    'id' => 'presensi-summary-'.$date,
                    'title' => "Hadir {$hadir} | Terlambat {$terlambat} | Alpha {$alpha}",
                    'start' => $date,
                    'end' => null,
                    'all_day' => true,
                    'type' => 'presensi_summary',
                    'color' => '#3B82F6',
                    'details' => [
                        'hadir' => $hadir,
                        'terlambat' => $terlambat,
                        'alpha' => $alpha,
                        'total' => $counts->sum(),
                    ],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function pkgTaskEvents(
        Request $request,
        CarbonImmutable $start,
        CarbonImmutable $end,
    ): array {
        $actor = $request->user();
        $siswaIds = $actor instanceof Siswa
            ? [$actor->id]
            : ($actor instanceof User && $actor->isTeacher()
                ? $actor->getAssignedSiswaIds()
                : Siswa::query()->active()->pluck('id')->all());
        $tasks = Karakter::query()
            ->where('is_active', true)
            ->whereNotNull('tanggal_selesai')
            ->whereDate('tanggal_selesai', '>=', $start->toDateString())
            ->where(function ($query) use ($end) {
                $query->whereNull('tanggal_mulai')
                    ->orWhereDate('tanggal_mulai', '<=', $end->toDateString());
            })
            ->get(['id', 'nama', 'tanggal_mulai', 'tanggal_selesai', 'kategori']);
        $submissionCounts = SiswaKarakterChecklist::query()
            ->whereIn('siswa_id', $siswaIds ?: [0])
            ->whereIn('karakter_id', $tasks->pluck('id'))
            ->whereNull('deleted_at')
            ->selectRaw('karakter_id, COUNT(DISTINCT siswa_id) as submission_count')
            ->groupBy('karakter_id')
            ->pluck('submission_count', 'karakter_id');

        return $tasks->map(function (Karakter $task) use ($actor, $siswaIds, $submissionCounts): array {
            $submitted = (int) ($submissionCounts[$task->id] ?? 0);
            $total = count($siswaIds);
            $details = [
                'deadline' => $task->tanggal_selesai->toDateString(),
                'submitted' => $actor instanceof Siswa ? $submitted > 0 : $submitted,
                'kategori' => $task->kategori_label,
            ];
            if ($actor instanceof User) {
                $details['total'] = $total;
            }

            return [
                'id' => 'pkg-'.$task->id,
                'title' => 'Tugas PKG: '.$task->nama,
                'start' => ($task->tanggal_mulai ?: $task->tanggal_selesai)->toDateString(),
                'end' => $task->tanggal_selesai->copy()->addDay()->toDateString(),
                'all_day' => true,
                'type' => 'pkg_task',
                'color' => $submitted >= $total && $total > 0 ? '#10B981' : '#F59E0B',
                'details' => $details,
            ];
        })->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function characterEvents(
        Request $request,
        CarbonImmutable $start,
        CarbonImmutable $end,
    ): array {
        $actor = $request->user();
        $siswaIds = $actor instanceof Siswa
            ? [$actor->id]
            : ($actor instanceof User && $actor->isTeacher()
                ? $actor->getAssignedSiswaIds()
                : Siswa::query()->active()->pluck('id')->all());
        $checks = TracerKarakter::query()
            ->whereIn('siswa_id', $siswaIds ?: [0])
            ->whereBetween('checked_at', [$start, $end])
            ->with('karakter')
            ->get()
            ->groupBy(fn (TracerKarakter $check) => $check->checked_at->toDateString());

        return $checks->map(function ($dailyChecks, string $date) use ($actor): array {
            if ($actor instanceof Siswa) {
                return [
                    'id' => 'karakter-'.$date,
                    'title' => 'Karakter: '.$dailyChecks->count(),
                    'start' => $date,
                    'end' => null,
                    'all_day' => true,
                    'type' => 'karakter',
                    'color' => '#8B5CF6',
                    'details' => [
                        'count' => $dailyChecks->count(),
                        'karakters' => $dailyChecks
                            ->map(fn (TracerKarakter $check) => $check->karakter?->nama ?? '-')
                            ->values()
                            ->all(),
                    ],
                ];
            }

            return [
                'id' => 'karakter-summary-'.$date,
                'title' => 'Karakter '.$dailyChecks->pluck('siswa_id')->unique()->count().' siswa ('.$dailyChecks->count().' ceklis)',
                'start' => $date,
                'end' => null,
                'all_day' => true,
                'type' => 'karakter_summary',
                'color' => '#8B5CF6',
                'details' => [
                    'siswa_count' => $dailyChecks->pluck('siswa_id')->unique()->count(),
                    'total_checks' => $dailyChecks->count(),
                ],
            ];
        })->values()->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function scheduleEvents(
        Request $request,
        CarbonImmutable $start,
        CarbonImmutable $end,
    ): array {
        $actor = $request->user();
        $audience = $actor instanceof Siswa ? 'siswa' : 'pamong';
        $rangeStart = Carbon::parse($start->toDateString())->startOfDay();
        $rangeEnd = Carbon::parse($end->toDateString())->endOfDay();

        return ScheduleReminder::query()
            ->with('creator')
            ->active()
            ->forAudience($audience)
            ->inDateRange($rangeStart, $rangeEnd)
            ->get()
            ->flatMap(fn (ScheduleReminder $schedule) => $schedule->expandToEvents($rangeStart, $rangeEnd))
            ->map(function (array $event): array {
                $details = $event['extendedProps'] ?? [];
                unset($details['url'], $details['admin_url'], $details['journal_url']);

                return [
                    'id' => (string) $event['id'],
                    'title' => (string) $event['title'],
                    'start' => (string) $event['start'],
                    'end' => $event['end'] ?? null,
                    'all_day' => (bool) ($event['allDay'] ?? false),
                    'type' => ($event['type'] ?? null) === ScheduleReminder::SOURCE_MATERI_RPP
                        ? 'materi_rpp'
                        : 'schedule',
                    'color' => (string) ($event['color'] ?? '#F97316'),
                    'details' => $details,
                ];
            })
            ->all();
    }

    public function scopedSchedules(User|Siswa $owner, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $token = $owner->currentAccessToken();
        if (! $owner->isActive() || ! $token instanceof PersonalAccessToken) {
            return [];
        }
        if ($owner instanceof Siswa) {
            if ($token->can('siswa') === $token->can('ortu')) {
                return [];
            }
            $audience = $token->can('ortu') ? 'ortu' : 'siswa';
            $grades = array_intersect(KbmTargets::GRADES, [$owner->school_grade]);
        } else {
            if ($owner->isLocked() || $owner->must_change_password || ! $token->can($owner->isGuru() ? 'kbm:guru' : '*')) {
                return [];
            }
            $audience = match (true) {
                $owner->isAdmin() => 'admin',
                $owner->isTeacher() => 'pamong',
                $owner->isPengurusPkg() => 'pengurus',
                $owner->isGuru() && $owner->teacherProfile?->is_active => 'guru',
                default => null,
            };
            if (! $audience) {
                return [];
            }
            $grades = match ($audience) {
                'pamong' => array_intersect(KbmTargets::GRADES, Siswa::active()->assignedTo($owner->id)->distinct()->pluck('school_grade')->all()),
                'admin', 'guru' => KbmTargets::GRADES,
                default => [],
            };
        }

        $events = $audience === 'siswa' ? $this->attendanceWindows($start, $end) : [];
        // New feeds require a persisted mobile token, not a transient session.
        if ($token->getKey()) {
            $activities = DB::table('kbm_activities')->whereNull('cancelled_at')
                ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
                ->whereJsonContains('audiences', $audience)
                ->where(fn ($q) => $q->whereNull('grade')->orWhereIn('grade', $grades))->get();
            foreach ($activities as $row) {
                $from = KbmPlanner::clock($row->start_time);
                $until = KbmPlanner::clock($row->end_time);
                $monthly = $row->type === 'pkg_monthly';
                // Never activate/replace a web attendance schedule for a calendar entry.
                // Prefer the targeted record over the generic matching attendance window.
                if ($monthly) {
                    unset($events["pkg-monthly-{$row->date}-$from-$until"]);
                }
                $id = 'activity-'.$row->id;
                $events[$id] = [
                    'id' => $id, 'type' => $row->type, 'title' => $row->title,
                    'start' => $row->date.'T'.$from, 'end' => $row->date.'T'.$until,
                    'all_day' => false, 'color' => $monthly ? '#0D9488' : '#7C3AED',
                    'details' => ['location' => $row->location, 'revision' => (int) $row->revision,
                        'open_time' => substr($from, 0, 5), 'close_time' => substr($until, 0, 5)],
                ];
            }
        } elseif ($audience !== 'siswa') {
            return [];
        }
        if ($grades) {
            $events += $this->publishedSessions($grades, $audience === 'guru' ? $owner->teacherProfile->id : null, $start, $end);
        }
        return array_values($events);
    }

    private function attendanceWindows(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $events = [];
        // Monthly PKG uses dated attendance windows, not undated default schedules.
        $windows = AttendanceSchedule::query()
            ->where('is_active', true)
            ->whereIn('target_audience', [AttendanceSchedule::TARGET_ALL, AttendanceSchedule::TARGET_SISWA])
            ->where(fn ($q) => $q->whereNotNull('start_date')->orWhereNotNull('end_date'))
            ->overlappingDateRange($start, $end)
            ->get(['start_date', 'end_date', 'days', 'open_time', 'close_time']);
        foreach ($windows as $window) {
            $first = ($window->start_date ?? $window->end_date)->toDateString();
            $last = ($window->end_date ?? $window->start_date)->toDateString();
            $open = $window->open_time->format('H:i:s');
            $close = $window->close_time->format('H:i:s');
            for ($day = $start; $day <= $end; $day = $day->addDay()) {
                $date = $day->toDateString();
                if ($date < $first || $date > $last || ($window->days && ! in_array(strtolower($day->format('l')), $window->days, true))) {
                    continue;
                }
                $id = "pkg-monthly-$date-$open-$close";
                $events[$id] = [
                    'id' => $id, 'title' => 'PKG Bulanan Generus', 'type' => 'pkg_monthly',
                    'start' => $date.'T'.$open, 'end' => $date.'T'.$close,
                    'all_day' => false, 'color' => '#0D9488',
                    'details' => ['open_time' => substr($open, 0, 5), 'close_time' => substr($close, 0, 5)],
                ];
            }
        }

        return $events;
    }

    private function publishedSessions(array $grades, ?int $teacherId, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $events = [];

        // Mirror KbmController::visible, not the shared, cross-grade schedule response.
        $sessions = TeacherScheduleSession::query()
            ->leftJoin('kbm_lessons as lesson', 'lesson.session_id', '=', 'teacher_schedule_sessions.id')
            ->where('status', 'scheduled')
            ->whereHas('period', fn ($q) => $q->where('status', 'published'))
            ->inSessionDays($start->toDateString(), $end->toDateString())
            ->where(fn ($q) => $q->whereNotNull('lesson.id')->orWhere(fn ($legacy) => $legacy
                ->whereIn('rombel', ['smp', 'sma'])
                ->whereHas('assignments', fn ($a) => $a->where('role', 'main')->where('confirmation_status', '!=', 'declined'))))
            ->when($teacherId, fn ($q) => $q->whereHas('assignments', fn ($a) => $a
                ->where('teacher_profile_id', $teacherId)->where('confirmation_status', '!=', 'declined')))
            ->get(['session_date', 'start_time', 'end_time', 'rombel']);
        foreach ($sessions as $session) {
            $matched = array_values(array_intersect($grades, KbmGroups::grades($session->rombel)));
            if (! $matched) {
                continue;
            }
            $date = $session->session_date->toDateString();
            $from = KbmPlanner::clock($session->start_time);
            $until = KbmPlanner::clock($session->end_time);
            $id = "kbm-$date-$from-$until-{$session->rombel}";
            $events[$id] = [
                'id' => $id, 'title' => 'KBM Generus', 'type' => 'kbm',
                'start' => $date.'T'.$from, 'end' => $date.'T'.$until,
                'all_day' => false, 'color' => '#2563EB',
                'details' => ['school_grade' => count($matched) === 1 ? $matched[0] : null, 'rombel' => $session->rombel],
            ];
        }

        return array_values($events);
    }

    private function attendanceColor(string $status): string
    {
        return match ($status) {
            'hadir' => '#10B981',
            'terlambat' => '#F59E0B',
            'izin' => '#3B82F6',
            'sakit' => '#8B5CF6',
            'alpha' => '#EF4444',
            default => '#6B7280',
        };
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function actorScope(Request $request): array
    {
        $actor = $request->user();

        if ($actor instanceof User) {
            return ['staff', $actor->isTeacher() ? 'binaan' : 'semua'];
        }

        if ($actor instanceof Siswa) {
            $isParent = $actor->currentAccessToken()?->can('ortu') ?? false;

            return $isParent ? ['ortu', 'anak'] : ['siswa', 'sendiri'];
        }

        abort(403, 'Token tidak didukung.');
    }
}
