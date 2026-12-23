<?php

namespace App\Services;

use App\Models\ScheduleReminder;
use App\Models\TeacherProfile;
use App\Models\TeacherSchedulePeriod;
use App\Models\TeacherScheduleSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class KbmPlanner
{
    public function __construct(private KbmTargets $targets, private TeacherSchedulePlanner $planner) {}

    public static function clock(string $value): string
    {
        // SQLite may retain the full datetime from a ScheduleReminder datetime cast.
        $time = substr($value, strrpos(' '.$value, ' '));
        return strlen($time) === 5 ? $time.':00' : $time;
    }

    // Lower ranks win. Only the two named positions have a direct profile competency.
    private static function competencyRank(TeacherProfile $teacher, array $minutes): int
    {
        $quran = max(0, (int) ($minutes['quran'] ?? 0));
        $hadith = max(0, (int) ($minutes['hadits'] ?? 0));
        $skills = array_intersect($teacher->competencies ?? [], array_keys(TeacherProfile::COMPETENCIES));
        if (!$skills || !$quran && !$hadith) {
            return 0;
        }
        if (in_array('all_materials', $skills, true)) {
            return -($quran + $hadith);
        }
        $matched = (in_array('quran', $skills, true) ? $quran : 0)
            + (in_array('hadith', $skills, true) ? $hadith : 0);
        return $matched ? -$matched : 1;
    }

    public function build(array $settings, bool $locking = false): array
    {
        $semester = (int) $settings['semester'];
        $range = $settings['period'] ?? null;
        $year = $range ? (int) substr($range['from'], 0, 4) : 2027;
        $first = CarbonImmutable::create($year, $semester === 2 ? 1 : 7, 1, 0, 0, 0, 'Asia/Jakarta');
        $limit = $first->addMonths(6);
        $from = $first->toDateString();
        $until = $limit->toDateString();
        $window = static function (CarbonImmutable $day) use ($settings): array {
            $night = strtolower($day->englishDayOfWeek);
            $start = self::clock($settings['times'][$night] ?? $settings['start_time']);
            return [$start, $day->setTimeFromTimeString($start)->addMinutes(90)->format('H:i:s')];
        };
        $excluded = $settings['excluded_dates'] ?? [];
        foreach ($excluded as $date) {
            if ($date < $from || $date >= $until || ($range && ($date < $range['from'] || $date > $range['to']))) {
                throw ValidationException::withMessages(['excluded_dates' => 'Tanggal di luar semester.']);
            }
        }
        $days = [];
        for ($day = $first; $day < $limit; $day = $day->addDay()) {
            if (in_array($day->dayOfWeekIso, [1, 2, 5], true) && ! in_array($day->toDateString(), $excluded, true)) {
                $days[] = $day;
            }
        }
        // Allocate against the semester, then retain original indices for the requested slice.
        // Never squeeze six months of targets into a monthly or weekly plan.
        $selected = $range ? array_filter($days, static function ($day) use ($range, $settings) {
            $date = $day->toDateString();
            return $date >= $range['from'] && $date <= $range['to']
                && in_array(strtolower($day->englishDayOfWeek), $settings['weekdays'], true);
        }) : $days;
        if (! $selected) {
            throw ValidationException::withMessages(['excluded_dates' => 'Tidak ada hari belajar.']);
        }

        $gaps = [];
        $lock = fn ($q) => $locking ? $q->lockForUpdate() : $q;
        $periods = $lock(TeacherSchedulePeriod::where('month', '>=', $from)->where('month', '<', $until))
            ->orderBy('month')->get()->groupBy(fn ($p) => $p->month->format('Y-m'));
        if (DB::table('kbm_plans')->where('published_term', $year.'-'.$semester)->exists()) {
            $gaps[] = "Semester $semester sudah terbit.";
        }
        if ($range && DB::table('kbm_plans')->where('published_term', self::term($settings))->exists()) {
            $gaps[] = 'Periode sudah terbit.';
        }
        $teachers = $lock(TeacherProfile::eligible())->with(['user' => $lock, 'user.role'])->orderBy('id')->get()
            ->filter(fn ($t) => $t->canServeRole('main') && (! $t->user_id || ($t->user?->isActive() && ! $t->user->isLocked())))
            ->keyBy('id');
        $capacity = (int)($settings['capacity'] ?? 0);
        $rooms = KbmSpaces::inventory($settings['rooms'] ?? [], $capacity);
        $roomLocks = $settings['room_locks'] ?? [];
        $references = $settings['references'] ?? [];
        $counts = ($capacity || $rooms) ? $lock(\App\Models\Siswa::active()->whereIn('school_grade',KbmTargets::GRADES))->pluck('school_grade')->countBy()->all() : [];
        $busy = $load = $classes = $slots = [];
        $existing = $lock(TeacherScheduleSession::where('session_date', '>=', $from)->where('session_date', '<', $until))
            ->with(['assignments' => $lock])->orderBy('id')->get();
        $linked = DB::table('kbm_lessons')->whereIn('session_id', $existing->modelKeys())->pluck('session_id')->flip();
        foreach ($existing as $session) {
            $date = $session->session_date->toDateString();
            $month = substr($date, 0, 7);
            $slots[$date][$session->rombel][] = $session;
            if ($session->status !== 'scheduled') {
                continue;
            }
            [$start, $end] = $window(CarbonImmutable::instance($session->session_date));
            $overlap = self::clock($session->start_time) < $end && self::clock($session->end_time) > $start;
            if ($overlap) {
                $classes[$date][$session->rombel][] = $session->id;
            }
            foreach ($session->assignments as $assignment) {
                if ($assignment->confirmation_status === 'declined') {
                    continue;
                }
                $id = $assignment->teacher_profile_id;
                $load[$month][$id] = ($load[$month][$id] ?? 0) + 1;
                if ($overlap) {
                    $busy[$date][$id][] = $assignment->id;
                }
            }
        }
        $rpp = $lock(ScheduleReminder::where('source_type', ScheduleReminder::SOURCE_MATERI_RPP)->where('is_active', true)
            ->where('start_date', '>=', $from)->where('start_date', '<', $until))->get();
        foreach ($rpp as $event) {
            [$start, $end] = $window(CarbonImmutable::instance($event->start_date));
            if (self::clock($event->getRawOriginal('start_time') ?: '00:00') < $end
                && self::clock($event->getRawOriginal('end_time') ?: '23:59') > $start) {
                $uid = $event->source_payload['teacher_user_id'] ?? null;
                if ($uid && ($profile = $teachers->firstWhere('user_id', $uid))) {
                    $busy[$event->start_date->toDateString()][$profile->id][] = 'RPP';
                }
            }
        }
        $calendar = $this->targets->calendar($settings, $days);
        $units = $this->targets->distribute($settings, $calendar, $gaps);
        $selectedCalendar = array_intersect_key($calendar, array_flip(array_map(fn ($day) => $day->toDateString(), $selected)));
        $rules = KbmGroups::rules($settings, $selectedCalendar);
        $pins = $settings['pins'] ?? [];
        $cleared = $settings['cleared_teachers'] ?? [];
        $sessions = $blocks = $reserved = [];
        foreach ($pins as $slot => $teacherKey) {
            $month = substr($slot, 0, 7);
            $reserved[$month][$teacherKey] = ($reserved[$month][$teacherKey] ?? 0) + 1;
        }
        $immutable = array_diff_key($calendar, $selectedCalendar);
        $now = now('Asia/Jakarta');
        foreach ($selected as $index => $day) {
            $date = $day->toDateString();
            $night = strtolower($day->englishDayOfWeek);
            [$start] = $window($day);
            $cursor = $day->setTimeFromTimeString($start);
            $fixed = $periods->has($day->format('Y-m')) || $cursor <= $now;
            if ($range && $cursor <= $now) {
                $gaps[] = "$date: waktu sudah dimulai";
            }
            if ($fixed) {
                $immutable[$date] = true;
            }
            foreach (KbmGroups::blocks($rules, $date, $night, $calendar[$date]) as [$groups, $minutes]) {
                $time = $cursor->format('H:i:s');
                $cursor = $cursor->addMinutes(array_sum($minutes));
                $blocks[] = [$index, $date, $night, $groups, $minutes, $time, $cursor->format('H:i:s')];
            }
        }
        $units = KbmGroups::move($units, $calendar, $settings['moves'] ?? [], $immutable);
        foreach ($blocks as [$index, $date, $night, $groups, $minutes, $start, $end]) {
            $month = substr($date, 0, 7);
            $period = $periods->get($month);
            $pool = [];
            $parallel = $pinned = [];
            foreach ($groups as $group) {
                $levels = array_unique(array_map(fn ($g) => substr($g, 0, 3), KbmGroups::grades($group)));
                $pinKey = $date.'@'.substr($start, 0, 5).'@'.$group;
                $pin = $pins[$pinKey] ?? null;
                unset($pins[$pinKey]);
                if ($pin && isset($immutable[$date])) {
                    throw ValidationException::withMessages(['pins' => 'Jadwal tetap tidak dapat diganti.']);
                }
                if ($pin) {
                    $pinned[$group] = $pin;
                }
                $pool[$group] = $teachers->filter(fn ($t) => !array_diff($levels, $t->rombels ?? [])
                    && (!$pin || KbmGroups::teacherKey($t->id) === $pin)
                    && in_array($night, $t->available_nights ?? [], true));
                if (! $period) {
                    $pool[$group] = $pool[$group]->reject(fn ($t) => isset($busy[$date][$t->id])
                        || ($t->monthly_limit && ($load[$month][$t->id] ?? 0)
                            + ($pin ? 0 : ($reserved[$month][KbmGroups::teacherKey($t->id)] ?? 0)) >= $t->monthly_limit))
                        ->sortBy(fn ($t) => [$range ? self::competencyRank($t, $minutes) : 0,
                            $load[$month][$t->id] ?? 0, $t->night_priorities[$night] ?? 9,
                            $t->participation_role === TeacherProfile::ROLE_AS_NEEDED, count($t->rombels), $t->id]);
                }
            }
            if (! $period) {
                uksort($pool, fn ($a, $b) => [!isset($pinned[$a]), $pool[$a]->count()] <=> [!isset($pinned[$b]), $pool[$b]->count()]);
            }
            $prefix = $date.'@'.substr($start,0,5).'@';
            $availableRooms = $rooms;
            $assignedRooms = [];
            if ($rooms) {
                foreach ($slots[$date] ?? [] as $other=>$records) {
                    foreach ($records as $record) {
                        if ($record->status !== 'scheduled' || !trim((string)$record->location)
                            || self::clock($record->start_time) >= $end || self::clock($record->end_time) <= $start) {
                            continue;
                        }
                        $key = mb_strtolower(trim(preg_replace('/\s+/u',' ', $record->location)));
                        if ($period && in_array($other,$groups,true) && self::clock($record->start_time) === $start
                            && self::clock($record->end_time) === $end) {
                            if (!isset($rooms[$key]) || isset($assignedRooms[$other])) {
                                $gaps[] = $prefix.$other.': periksa ruang sesi tetap di inventaris';
                            } else {
                                $assignedRooms[$other] = $rooms[$key];
                            }
                        }
                        if (isset($rooms[$key]) && !isset($availableRooms[$key])) {
                            $gaps[] = $prefix.'ruang sesi tetap bentrok';
                        }
                        unset($availableRooms[$key]);
                    }
                }
                foreach ($groups as $group) {
                    if (isset($immutable[$date], $roomLocks[$prefix.$group])) {
                        throw ValidationException::withMessages(['room'=>'Ruang sesi tetap tidak dapat diganti.']);
                    }
                }
                $assignedRooms += KbmSpaces::assign(array_diff($groups,array_keys($assignedRooms)),$prefix,$counts,$availableRooms,$roomLocks,$gaps);
            }
            $placed = [];
            foreach ($pool as $group => $choices) {
                if (isset($pinned[$group])) {
                    $reserved[$month][$pinned[$group]]--;
                }
                $slot = "$date $group".(count($minutes) === 1 ? ' '.array_key_first($minutes) : '');
                $grades = KbmGroups::grades($group);
                $conflicts = [];
                foreach ($classes[$date] ?? [] as $other => $ids) {
                    if (array_intersect($grades, KbmGroups::grades($other))) {
                        array_push($conflicts, ...$ids);
                    }
                }
                $teacher = $session = $main = null;
                $vacant = isset($cleared[$prefix.$group]) || (!$period && !isset($immutable[$date])
                    && ($settings['mode'] ?? 'automatic') === 'manual' && !isset($pinned[$group]));
                if ($vacant) {
                    unset($cleared[$prefix.$group]);
                    if (isset($immutable[$date]) || isset($pinned[$group])) {
                        throw ValidationException::withMessages(['clear_teacher.slot' => 'Jadwal tetap atau terkunci tidak dapat dikosongkan.']);
                    }
                    $gaps[] = "$slot: guru";
                    if ($conflicts) {
                        $gaps[] = "$slot: bentrok dengan sesi periode lain";
                    }
                } elseif ($period) {
                    // Existing periods are immutable, including empty or unrelated drafts.
                    $rows = collect($slots[$date][$group] ?? [])->where('period_id', $period->first()->id);
                    $session = $rows->first(fn ($s) => $s->status === 'scheduled'
                        && self::clock($s->start_time) === $start && self::clock($s->end_time) === $end);
                    $main = $session?->mainAssignment();
                    $teacher = $main ? $choices->get($main->teacher_profile_id) : null;
                    $reason = match (true) {
                        $period->count() !== 1 => 'periode ganda',
                        $period->first()->status !== 'published' => 'periode belum terbit',
                        $rows->isEmpty() => 'sesi belum ada',
                        ! $session => "perlu sesi aktif {$start}–{$end}; ada ".$rows->map(fn ($s) => "{$s->start_time}–{$s->end_time} ($s->status)")->implode(', '),
                        $linked->has($session->id) => 'sudah terhubung KBM',
                        $conflicts !== [$session->id] => 'bentrok rombel',
                        ! $main || $session->assignments->where('role', 'main')->count() !== 1 => 'perlu satu guru utama',
                        $main->confirmation_status === 'declined' => 'guru utama menolak',
                        ! $teacher => 'guru utama tidak aktif atau tidak bersedia untuk rombel/malam ini',
                        ($busy[$date][$teacher->id] ?? []) !== [$main->id] => 'guru utama bentrok jadwal/RPP',
                        $teacher->monthly_limit && $load[$month][$teacher->id] > $teacher->monthly_limit => 'guru utama melebihi batas bulanan',
                        default => null,
                    };
                    if ($reason) {
                        $gaps[] = "$slot: $reason";
                        $teacher = null;
                    }
                } elseif (isset($immutable[$date]) && (!empty($settings['groups']) || !empty($settings['moves']) || !empty($settings['pins']))) {
                    $gaps[] = "$slot: waktu sudah dimulai";
                } elseif ($conflicts) {
                    $gaps[] = "$slot: bentrok dengan sesi periode lain";
                } else {
                    $teacher = $choices->first(fn ($t) => !isset($parallel[$t->id]));
                    if ($teacher) {
                        $parallel[$teacher->id] = true;
                        $load[$month][$teacher->id] = ($load[$month][$teacher->id] ?? 0) + 1;
                    } else {
                        $gaps[] = "$slot: guru";
                    }
                }
                $targets = [];
                foreach (['smp', 'sma'] as $level) {
                    foreach ($units[$level][$index] ?? [] as $unit) {
                        if (in_array($unit['grade'], $grades, true) && isset($minutes[$unit['pos'] ?? 'other'])) {
                            if (isset($unit['key'], $settings['references'][$unit['key']])) {
                                $unit['reference'] = KbmAcademic::reference($unit, $settings['references'][$unit['key']]);
                                unset($references[$unit['key']]);
                            }
                            $targets[] = $unit;
                        }
                    }
                }
                $room = [];
                if ($capacity || $rooms) {
                    $size = array_sum(array_intersect_key($counts,array_flip($grades)));
                    if (isset($assignedRooms[$group]) && $size > $assignedRooms[$group]['capacity']) {
                        $gaps[] = "$slot: kapasitas ruang tidak cukup";
                    } elseif ($capacity && $size > $capacity) {
                        $gaps[] = "$slot: kapasitas $size/$capacity";
                    }
                    $merge = null;
                    if ($teacher) {
                        $placed[$group] = [$teacher,$size];
                    } elseif (!$vacant && !$period && !$conflicts && !isset($pinned[$group]) && !isset($immutable[$date])) {
                        foreach ($placed as $candidate=>[$assigned,$taken]) {
                            $max = $rooms ? ($assignedRooms[$candidate]['capacity'] ?? 0) : $capacity;
                            if ($taken + $size <= $max && $choices->has($assigned->id)) {
                                $merge = $candidate;
                                $placed[$candidate][1] += $size;
                                break;
                            }
                        }
                    }
                    $room = ['headcount'=>$size,'merge_with'=>$merge];
                    if ($rooms) {
                        $room['room'] = $assignedRooms[$group] ?? null;
                    }
                }
                $sessions[] = ($vacant ? ['teacher_cleared' => true] : []) + $room + [
                    'date' => $date, 'semester' => $semester, 'rombel' => $group,
                    'start_time' => substr($start, 0, 5), 'end_time' => substr($end, 0, 5),
                    'teacher' => $teacher?->publicDisplayName(), 'profile' => $teacher?->id,
                    'existing' => $session ? [$session->id, $session->period_id, $main?->id] : null,
                    'minutes' => $minutes, 'targets' => $targets,
                ];
            }
        }
        if ($cleared) {
            throw ValidationException::withMessages(['clear_teacher.slot' => 'Slot guru tidak ditemukan.']);
        }
        if ($roomLocks || $references) {
            throw ValidationException::withMessages(['from_draft'=>'Slot ruang atau target rujukan tidak ditemukan.']);
        }
        if ($pins) {
            throw ValidationException::withMessages(['pins' => 'Slot guru terkunci tidak ditemukan.']);
        }
        return compact('sessions', 'gaps');
    }

    // JSON object keys can be reordered by MySQL. Preserve list order and strict scalar types.
    private function canonical(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }
        return array_map(fn ($item) => is_array($item) ? $this->canonical($item) : $item, $value);
    }

    public static function lessonId(int $session): string
    {
        $name = hash_hmac('sha256', 'kbm-session:'.$session, app('encrypter')->getKey());
        return (string) \Ramsey\Uuid\Uuid::uuid5(\Ramsey\Uuid\Uuid::NAMESPACE_URL, $name);
    }

    private static function term(array $settings): string
    {
        return isset($settings['period'])
            ? 'period:'.$settings['period']['from'].':'.$settings['period']['to']
            : '2027-'.$settings['semester'];
    }

    public function readySnapshot(object $plan, bool $locking = false): ?array
    {
        $settings = json_decode($plan->settings, true, flags: JSON_THROW_ON_ERROR);
        try {
            $snapshot = $this->build($settings, $locking);
        } catch (ValidationException $exception) {
            if (!isset($settings['period'])) {
                throw $exception;
            }
            // A saved pin/room can become immutable after another publication.
            return null;
        }
        $saved = json_decode($plan->snapshot, true, flags: JSON_THROW_ON_ERROR);
        return !$snapshot['gaps'] && $this->canonical($saved) === $this->canonical($snapshot) ? $snapshot : null;
    }

    public function publish(object $plan, int $actor): void
    {
        $settings = json_decode($plan->settings, true, flags: JSON_THROW_ON_ERROR);
        $snapshot = $this->readySnapshot($plan, true);
        abort_unless($snapshot, 409, 'Jadwal berubah atau belum lengkap.');
        $teachers = TeacherProfile::whereIn('id', array_column($snapshot['sessions'], 'profile'))->get()->keyBy('id');
        $periods = [];
        foreach ($snapshot['sessions'] as $row) {
            $sessionId = $row['existing'][0] ?? null;
            if (! $sessionId) {
                $month = substr($row['date'], 0, 7).'-01';
                $period = $periods[$month] ??= TeacherSchedulePeriod::withoutEvents(fn () => TeacherSchedulePeriod::create([
                    'month' => $month, 'created_by' => $actor, 'status' => 'draft',
                ]));
                $session = TeacherScheduleSession::create([
                    'period_id' => $period->id, 'session_date' => $row['date'], 'rombel' => $row['rombel'],
                    'location' => $row['room']['name'] ?? null,
                    'start_time' => self::clock($row['start_time']), 'end_time' => self::clock($row['end_time']), 'status' => 'scheduled',
                ]);
                $this->planner->createAssignment($session, $teachers[$row['profile']], 'main', 'kbm', true, $actor);
                $sessionId = $session->id;
            }
            if (isset($row['room'])) {
                $settings['published_rooms'][self::lessonId($sessionId)] = $row['room'];
            }
            DB::table('kbm_lessons')->insert([
                'id' => self::lessonId($sessionId), 'plan_id' => $plan->id, 'session_id' => $sessionId,
                'minutes' => json_encode($row['minutes'], JSON_THROW_ON_ERROR),
                'targets' => json_encode($row['targets'], JSON_THROW_ON_ERROR),
            ]);
        }
        foreach ($periods as $period) {
            $period->updateQuietly(['status' => 'published', 'published_by' => $actor, 'published_at' => now()]);
        }
        DB::table('kbm_plans')->where('id', $plan->id)->update([
            'settings'=>json_encode($settings, JSON_THROW_ON_ERROR),
            'published_term' => self::term($settings),
            'published_by' => $actor, 'published_at' => now(), 'updated_at' => now(),
        ]);
    }
}
