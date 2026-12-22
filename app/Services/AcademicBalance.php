<?php

namespace App\Services;

use App\Models\ScheduleReminder;
use App\Models\TeacherProfile;
use App\Models\TeacherSchedulePeriod;
use App\Models\TeacherScheduleSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AcademicBalance
{
    public function __construct(private KbmPlanner $planner) {}

    private function slots(array $snapshot): array
    {
        $slots = [];
        foreach ($snapshot['sessions'] as $row) {
            $key = $row['date'].'@'.$row['start_time'].'@'.$row['rombel'];
            abort_if(isset($slots[$key]), 409, 'Slot ganda.');
            $slots[$key] = $row;
        }
        ksort($slots);
        return $slots;
    }

    // JSON object order is not stable in MySQL. List order and scalar types matter.
    private function canonical(array $data): array
    {
        if (!array_is_list($data)) {
            ksort($data);
        }
        return array_map(fn ($v) => is_array($v) ? $this->canonical($v) : $v, $data);
    }

    public function simulate(object $plan, ?string $month, bool $locking): array
    {
        $settings = json_decode($plan->settings, true, flags: JSON_THROW_ON_ERROR);
        $source = json_decode($plan->snapshot, true, flags: JSON_THROW_ON_ERROR);
        abort_unless(isset($settings['semester'], $settings['start_time'], $source['sessions'], $source['gaps']), 409, 'Susun ulang draf lama.');
        abort_if(DB::table('kbm_plans')->where('published_term', '2027-'.$settings['semester'])->exists(), 409, 'Semester sudah terbit.');
        $fresh = $this->planner->build($settings, $locking);
        abort_if($this->canonical($fresh) !== $this->canonical($source), 409, 'Data jadwal berubah. Susun ulang draf terlebih dahulu.');
        $slots = $this->slots($source);
        $first = CarbonImmutable::create(2027, $settings['semester'] == 2 ? 1 : 7, 1, 0, 0, 0, 'Asia/Jakarta');
        $months = array_map(fn ($i) => $first->addMonths($i)->format('Y-m'), range(0, 5));
        abort_if($month !== null && !in_array($month, $months, true), 422);
        $from = $first->toDateString();
        $until = $first->addMonths(6)->toDateString();
        $fixed = TeacherSchedulePeriod::where('month', '>=', $from)->where('month', '<', $until)
            ->get()->mapWithKeys(fn ($p) => [$p->month->format('Y-m') => true]);
        $teachers = TeacherProfile::eligible()->with('user.role')->orderBy('id')->get()
            ->filter(fn ($t) => $t->canServeRole('main') && (!$t->user_id || ($t->user?->isActive() && !$t->user->isLocked())))
            ->keyBy('id');
        $start = KbmPlanner::clock($settings['start_time']);
        $end = $first->setTimeFromTimeString($start)->addMinutes(90)->format('H:i:s');
        $before = $busy = $parallel = $movable = $labels = [];
        // Count all live assignments once (including backups), not again via linked draft rows.
        $live = TeacherScheduleSession::where('status', 'scheduled')->where('session_date', '>=', $from)
            ->where('session_date', '<', $until)->with('assignments')->get();
        foreach ($live as $session) {
            $date = $session->session_date->toDateString();
            $m = substr($date, 0, 7);
            foreach ($session->assignments as $assignment) {
                if ($assignment->confirmation_status === 'declined') {
                    continue;
                }
                $id = $assignment->teacher_profile_id;
                $before[$id][$m] = ($before[$id][$m] ?? 0) + 1;
                if (KbmPlanner::clock($session->start_time) < $end && KbmPlanner::clock($session->end_time) > $start) {
                    $busy[$date][$id] = true;
                }
            }
        }
        $events = ScheduleReminder::where('source_type', ScheduleReminder::SOURCE_MATERI_RPP)->where('is_active', true)
            ->where('start_date', '>=', $from)->where('start_date', '<', $until)->get();
        foreach ($events as $event) {
            if (KbmPlanner::clock($event->getRawOriginal('start_time') ?: '00:00') < $end
                && KbmPlanner::clock($event->getRawOriginal('end_time') ?: '23:59') > $start
                && ($uid = $event->source_payload['teacher_user_id'] ?? null)) {
                foreach ($teachers->where('user_id', $uid) as $teacher) {
                    $busy[$event->start_date->toDateString()][$teacher->id] = true;
                }
            }
        }
        $now = now('Asia/Jakarta')->format('Y-m-d H:i');
        foreach ($slots as $key => $row) {
            $m = substr($key, 0, 7);
            $id = $row['profile'];
            if ($id && !$row['existing']) {
                $before[$id][$m] = ($before[$id][$m] ?? 0) + 1;
                $parallel[substr($key, 0, 16)][$id] = true;
            }
            $labels[$key] = match (true) {
                (bool) $row['existing'], $fixed->has($m), $row['date'].' '.$settings['start_time'] <= $now => 'Tetap',
                isset($settings['pins'][$key]) => 'Dikunci',
                isset($settings['cleared_teachers'][$key]), !empty($row['teacher_cleared']) => 'Dikosongkan',
                !$id => 'Kosong',
                $month && $month !== $m => 'Di luar pilihan',
                default => 'Otomatis',
            };
            if ($labels[$key] === 'Otomatis') {
                $movable[$key] = $id;
            }
        }
        $after = $before;
        $total = array_map('array_sum', $before);
        $changes = [];
        // Never increase either sum of squared loads; strictly reduce at least one.
        // Revisit untouched rows as later transfers open up new options.
        do {
            $progress = false;
            foreach ($movable as $key => $old) {
                if (isset($changes[$key]) || $total[$old] < 2) {
                    continue;
                }
                $row = $slots[$key];
                $date = $row['date'];
                $m = substr($key, 0, 7);
                $block = substr($key, 0, 16);
                $night = strtolower(CarbonImmutable::parse($date)->englishDayOfWeek);
                $levels = array_unique(array_map(fn ($g) => substr($g, 0, 3), KbmGroups::grades($row['rombel'])));
                $best = null;
                foreach ($teachers as $id => $t) {
                    $load = $after[$id][$m] ?? 0;
                    $semesterGap = $total[$old] - ($total[$id] ?? 0);
                    $monthGap = $after[$old][$m] - $load;
                    if ($semesterGap < 1 || $monthGap < 1 || max($semesterGap, $monthGap) < 2
                        || ($t->monthly_limit && $load >= $t->monthly_limit) || isset($busy[$date][$id])
                        || isset($parallel[$block][$id]) || array_diff($levels, $t->rombels ?? [])
                        || !in_array($night, $t->available_nights ?? [], true)) {
                        continue;
                    }
                    $rank = [$total[$id] ?? 0, $load, $t->night_priorities[$night] ?? 9,
                        $t->participation_role === TeacherProfile::ROLE_AS_NEEDED, $id];
                    if ($best === null || $rank < $best) {
                        $best = $rank;
                    }
                }
                if ($best === null) {
                    continue;
                }
                $new = $best[4];
                unset($parallel[$block][$old]);
                $parallel[$block][$new] = true;
                $total[$old]--;
                $total[$new] = ($total[$new] ?? 0) + 1;
                $after[$old][$m]--;
                $after[$new][$m] = ($after[$new][$m] ?? 0) + 1;
                $changes[$key] = $new;
                $progress = true;
            }
        } while ($progress);

        $snapshot = $source;
        $pins = [];
        if ($changes) {
            $expected = $slots;
            $affected = [];
            foreach ($changes as $key => $id) {
                $expected[$key]['profile'] = $id;
                $expected[$key]['teacher'] = $teachers[$id]->publicDisplayName();
                $affected[substr($key, 0, 7)] = true;
                $pins[$key] = KbmGroups::teacherKey($id);
            }
            // A pin can reorder automatic choices. Stabilise only affected months if
            // necessary, then require an exact planner round-trip, including rooms/targets.
            $snapshot = $this->rebuild($settings, $pins, $expected, $source['gaps'], $locking);
            if (!$snapshot) {
                foreach ($movable as $key => $id) {
                    if (isset($affected[substr($key, 0, 7)])) {
                        $pins[$key] ??= KbmGroups::teacherKey($id);
                    }
                }
                $snapshot = $this->rebuild($settings, $pins, $expected, $source['gaps'], $locking);
            }
            if (!$snapshot) {
                $snapshot = $source;
                $changes = $pins = [];
                $after = $before;
            }
        }
        if ($pins) {
            $settings['pins'] = $pins + ($settings['pins'] ?? []);
        }
        $matrix = $groups = $counts = [];
        foreach ($slots as $key => $row) {
            $groups[$row['rombel']] = true;
            $matrix[$row['date']][$row['rombel']][] = [
                'slot' => $key, 'time' => $row['start_time'], 'label' => $labels[$key],
                'teacher' => $row['profile'] ? $row['teacher'].' ('.substr(KbmGroups::teacherKey($row['profile']), 0, 6).')' : null,
                'next' => isset($changes[$key]) ? $teachers[$changes[$key]]->publicDisplayName().' ('.substr($pins[$key], 0, 6).')' : null,
                'pin' => isset($pins[$key]),
            ];
        }
        foreach ($teachers as $id => $t) {
            $counts[] = ['name' => $t->publicDisplayName(), 'code' => substr(KbmGroups::teacherKey($id), 0, 6),
                'limit' => $t->monthly_limit, 'before' => $before[$id] ?? [], 'after' => $after[$id] ?? []];
        }
        $summary = compact('matrix', 'groups', 'counts', 'months', 'month') + [
            'id' => $plan->id, 'semester' => $settings['semester'], 'changed' => count($changes),
            'pinned' => count($pins), 'gaps' => count($snapshot['gaps']),
        ];
        $summary['token'] = hash_hmac('sha256', json_encode([$summary, $settings, $snapshot], JSON_THROW_ON_ERROR), app('encrypter')->getKey());
        return compact('summary', 'settings', 'snapshot');
    }

    private function rebuild(array $settings, array $pins, array $expected, array $gaps, bool $locking): ?array
    {
        $settings['pins'] = $pins + ($settings['pins'] ?? []);
        if (count($settings['pins']) > 1500) {
            return null;
        }
        try {
            $candidate = $this->planner->build($settings, $locking);
        } catch (ValidationException) {
            return null;
        }
        $actual = $candidate['gaps'];
        sort($actual);
        sort($gaps);
        return $actual === $gaps && $this->canonical($this->slots($candidate)) === $this->canonical($expected)
            ? $candidate : null;
    }
}
