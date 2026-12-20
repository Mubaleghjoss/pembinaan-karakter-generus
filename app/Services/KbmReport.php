<?php

namespace App\Services;

use App\Models\Siswa;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class KbmReport
{
    private const EMPTY = ['planned_grade_minutes'=>0, 'reported_grade_minutes'=>0, 'delivered_grade_minutes'=>null];

    private function bounds(string $period, string $date): array
    {
        $d = CarbonImmutable::parse($date, 'Asia/Jakarta');
        [$start, $end] = match ($period) {
            'day' => [$d, $d],
            'week' => [$d->startOfWeek(1), $d->endOfWeek(0)],
            'month' => [$d->startOfMonth(), $d->endOfMonth()],
            'semester' => $d->month <= 6 ? [$d->startOfYear(), $d->startOfMonth()->month(6)->endOfMonth()] : [$d->month(7)->startOfMonth(), $d->endOfYear()],
            'year' => [$d->startOfYear(), $d->endOfYear()],
        };
        return [max('2027-01-01', $start->toDateString()), min('2027-12-31', $end->toDateString())];
    }

    public function build(Request $request, array $input, Collection $rows, array $grades, string $role, User|Siswa $actor): array
    {
        [$from, $to] = $this->bounds($input['period'], $input['date']);
        $rows = $rows->filter(fn ($r) => $r->session_date->toDateString() >= $from && $r->session_date->toDateString() <= $to);
        $grades = array_values(array_intersect($grades, $rows->flatMap(fn ($r) => KbmGroups::grades($r->rombel))->all()));
        if (isset($input['grade'])) {
            abort_unless(in_array($input['grade'], $grades, true), 404);
            $grades = [$input['grade']];
        }
        $roster = app(KbmRoom::class)->roster($request, $role, $grades, $actor->id);
        if (isset($input['student'])) {
            // Eloquent only() looks up primary keys and discards the opaque roster keys.
            $roster = $roster->toBase()->only($input['student']);
            abort_if($roster->isEmpty(), 404);
            $grades = [$roster->first()->school_grade];
        }
        $rows = $rows->filter(fn ($r) => array_intersect($grades, KbmGroups::grades($r->rombel)));
        $duties = in_array($role, ['admin','guru'], true) ? $this->duties($rows, $role === 'guru' ? $actor->teacherProfile->id : null, $actor->id) : [];
        $now = now('Asia/Jakarta');
        $asOf = min($to, $now->toDateString());
        $groups = $byGrade = $targets = $ratings = [];
        $reminders = [];
        $queue = $input['reminders'] ?? false;
        $today = $now->toDateString();
        $window = $input['window'] ?? 'due';
        $state = $input['state'] ?? 'all';
        $through = in_array($window, ['all','upcoming'], true) ? $now->copy()->addDays(7)->toDateString() : $today;
        $hasTasks = [];
        $people = $queue ? $roster->mapWithKeys(fn ($s,$key) => [$s->id => ['student'=>$key,'name'=>$s->nama,'grade'=>$s->school_grade]]) : [];
        $total = self::EMPTY;
        $unmapped = 0;
        $ids = $roster->pluck('id')->all();
        // Consume sessions in schedule order, then revisions by append ID (including clears).
        foreach ($rows->chunk(300) as $batch) {
            $lessons = $batch->pluck('uuid');
            $delivery = DB::table('kbm_deliveries')->whereIn('lesson_id', $lessons)->whereIn('grade', $grades)
                ->get(['lesson_id','grade','pos','percent'])->keyBy(fn ($d) => "$d->lesson_id:$d->grade:$d->pos");
            $scores = DB::table('kbm_assessments')->whereIn('lesson_id', $lessons)->whereIntegerInRaw('siswa_id', $ids)
                ->orderBy('id')->get(['id','rubric','lesson_id','siswa_id','target','rating'])->groupBy('lesson_id');
            if ($queue) {
                $saved = DB::table('kbm_followups as f')->leftJoin('kbm_followup_contacts as c','c.task_id','=','f.id')
                    ->whereIntegerInRaw('assessment_id', $scores->collapse()->pluck('id')->all())
                    ->get(['f.id','f.assessment_id','f.due','f.kind','f.completed_at','c.contacted_at'])->groupBy('assessment_id');
            }
            foreach ($batch as $r) {
                $minutes = json_decode($r->minutes ?? 'null', true);
                if (!$minutes) {
                    $unmapped++;
                    continue;
                }
                $date = $r->session_date->toDateString();
                $ended = $date.' '.KbmPlanner::clock($r->end_time) <= $now->format('Y-m-d H:i:s');
                $visible = array_intersect($grades, KbmGroups::grades($r->rombel));
                foreach ($visible as $grade) {
                    foreach ($minutes as $pos => $length) {
                        $percent = $delivery->get("$r->uuid:$grade:$pos")?->percent;
                        $group = $r->rombel;
                        $groups["$group:$grade:$pos"] ??= compact('group','grade','pos') + self::EMPTY;
                        $byGrade[$grade] ??= ['grade'=>$grade] + self::EMPTY;
                        $this->add($groups["$group:$grade:$pos"], $length, $percent);
                        $this->add($byGrade[$grade], $length, $percent);
                        $this->add($total, $length, $percent);
                    }
                }
                if (!$ended) {
                    continue;
                }
                $mapped = [];
                foreach (json_decode($r->targets ?? '[]', true) as $t) {
                    if (!isset($t['key'], $t['pos'], $minutes[$t['pos']]) || !in_array($t['grade'], $visible, true)) {
                        continue;
                    }
                    $key = $t['key'];
                    $mapped[$key] = $t['grade'];
                    $targets[$t['grade']][$key] ??= ['target'=>$key,'title'=>KbmEvidence::display($t['title']),'pos'=>$t['pos'],'first'=>$date,
                        'rubric_guide'=>KbmAcademic::guide($t),'reference'=>$t['reference'] ?? null];
                    $targets[$t['grade']][$key]['last'] = $date;
                }
                // Revisions supersede inside one lesson, not across the year.
                foreach (collect($scores->get($r->uuid, []))->keyBy(fn ($a) => $a->siswa_id.':'.$a->target) as $a) {
                    if (isset($mapped[$a->target])) {
                        $grade = $mapped[$a->target];
                        $ratings[$grade][$a->siswa_id][$a->target] = [$a->rating, $date, $a->id, $a->rubric];
                        if ($queue && $a->rating && $people[$a->siswa_id]['grade'] === $grade) {
                            foreach ($saved->get($a->id, []) as $task) {
                                $hasTasks[$a->siswa_id][$a->target] = true;
                                if ($task->completed_at !== null || $task->due > $through) {
                                    continue;
                                }
                                $reminders[] = $people[$a->siswa_id] + ['lesson'=>$r->uuid,'date'=>$date,'target'=>$a->target,
                                    'title'=>$targets[$grade][$a->target]['title'],'assessment'=>KbmEvidence::key($a->id),
                                    'task'=>$task->id,'kind'=>$task->kind,'due'=>$task->due,'contacted'=>$task->contacted_at !== null];
                            }
                        }
                    }
                }
            }
        }
        $students = $details = $counts = [];
        $tasks = collect();
        if ($roster->count() === 1) {
            $learner = $roster->first();
            $tasks = app(KbmEvidence::class)->tasks(array_column($ratings[$learner->school_grade][$learner->id] ?? [],2));
        }
        foreach ($roster as $student => $s) {
            $grade = $s->school_grade;
            $summary = ['possible'=>0,'assessed'=>0,'sum'=>0,'remedial'=>0,'overdue'=>0,'rotation'=>0,'murojaah'=>0];
            foreach ($targets[$grade] ?? [] as $key => $target) {
                [$rating, $rated, $assessment, $rubric] = $ratings[$grade][$s->id][$key] ?? [null,null,null,null];
                $summary['possible']++;
                $summary['assessed'] += (int) ($rating !== null);
                $summary['sum'] += $rating ?? 0;
                $action = match (true) {
                    $rating === null => 'rotation',
                    $rating < 3 => 'remedial',
                    default => 'murojaah',
                };
                $due = CarbonImmutable::parse($rated ?? $target['first'])->addDays($action === 'murojaah' ? 14 : 7)->toDateString();
                if ($queue && $rating !== null && !isset($hasTasks[$s->id][$key]) && $due <= $today) {
                    $reminders[] = $people[$s->id] + ['target'=>$key,'title'=>$target['title'],'kind'=>$action,'due'=>$due,
                        'lesson'=>null,'date'=>null,'assessment'=>null,'task'=>null,'contacted'=>false];
                }
                $overdue = $due < $asOf;
                $summary['overdue'] += (int) $overdue;
                if ($action !== 'murojaah' || $due <= $asOf) {
                    $summary[$action]++;
                }
                if ($roster->count() === 1) {
                    $details[] = $target + compact('rating','rated','action','due','overdue')
                        + ['rubric'=>json_decode($rubric ?? 'null',true),'tasks'=>$tasks->get($assessment,[])];
                }
            }
            $students[] = ['student'=>$student,'name'=>$s->nama,'grade'=>$grade] + $this->metrics($summary);
            foreach ($summary as $k => $v) {
                $counts[$grade][$k] = ($counts[$grade][$k] ?? 0) + $v;
                $counts['all'][$k] = ($counts['all'][$k] ?? 0) + $v;
            }
        }
        if ($queue) {
            $markers = app(KbmReminderDigest::class)->markers($today);
            return collect($reminders)->filter(fn ($item) => match ($state) {
                'pending' => $item['task'] && !$item['contacted'],
                'contacted' => $item['contacted'],
                default => true,
            })->map(function ($item) use ($today, $role, $markers) {
                $timing = $item['due'] < $today ? 'late' : ($item['due'] === $today ? 'today' : 'upcoming');
                $action = !$item['task'] || $timing === 'upcoming' ? null : match ($role) {
                    'guru'=>'complete', 'teacher'=>$item['contacted'] ? null : 'contact', default=>null,
                };
                return $item + compact('timing','action') + [
                    'label'=>KbmEvidence::label($item['kind']), 'overdue'=>$timing === 'late',
                    'scheduled'=>$item['task'] && isset($markers[hash('sha256', $item['task'])])
                        && !($role === 'teacher' && $item['contacted']),
                ];
            })->filter(fn ($item) => in_array($window, ['all','due'], true) || $item['timing'] === $window)
                ->sortBy(fn ($item) => [!$item['task'], $role === 'teacher' && $item['contacted'], $item['due'], $item['task']])
                ->values()->all();
        }
        foreach ($grades as $g) {
            $byGrade[$g] = ($byGrade[$g] ?? ['grade'=>$g] + self::EMPTY) + $this->metrics($counts[$g] ?? []);
        }
        return compact('from','to','duties','students','details','unmapped') + ['as_of'=>$asOf,'groups'=>array_values($groups),
            'grades'=>array_values($byGrade), 'metrics'=>$total + $this->metrics($counts['all'] ?? [])];
    }

    private function add(array &$row, int $minutes, ?int $percent): void
    {
        $row['planned_grade_minutes'] += $minutes;
        if ($percent !== null) {
            $row['reported_grade_minutes'] += $minutes;
            $row['delivered_grade_minutes'] += $minutes * $percent / 100;
        }
    }

    private function metrics(array $counts): array
    {
        $counts += ['possible'=>0,'assessed'=>0,'sum'=>0,'remedial'=>0,'overdue'=>0,'rotation'=>0,'murojaah'=>0];
        $n = $counts['assessed'];
        $counts['unassessed'] = $counts['possible'] - $n;
        $counts['coverage'] = $counts['possible'] ? $n / $counts['possible'] : null;
        $counts['mastery_mean'] = $n ? $counts['sum'] / $n : null;
        unset($counts['sum']);
        return $counts;
    }

    private function duties(Collection $rows, ?int $only, int $actor): array
    {
        // Ordered intervals: count only the uncovered tail, even across parallel rooms and roles.
        $result = $until = $intervals = [];
        $now = now()->timestamp;
        $actual = DB::table('kbm_duties')->whereIn('lesson_id',$rows->pluck('uuid'))->whereNotNull('checked_out')
            ->when($only, fn ($q) => $q->where('teacher_profile_id',$only)->where('guru_id', $actor))->get()->keyBy(fn ($d) => "$d->lesson_id:$d->teacher_profile_id");
        foreach ($rows as $r) {
            $date = $r->session_date->toDateString();
            $start = strtotime($date.' '.KbmPlanner::clock($r->start_time).' +0700');
            $end = strtotime($date.' '.KbmPlanner::clock($r->end_time).' +0700');
            if (!$start || !$end || $end <= $start) {
                continue;
            }
            foreach ($r->assignments as $assignment) {
                $id = $assignment->teacher_profile_id;
                if (!$assignment->teacher || ($only && $id != $only) || $assignment->confirmation_status === 'declined') {
                    continue;
                }
                $result[$id] ??= ['teacher'=>KbmGroups::teacherKey($id),'name'=>$assignment->teacher->publicDisplayName(),'minutes'=>0];
                $record = $actual->get("$r->uuid:$id");
                $result[$id]['actual_seconds'] ??= 0;
                if ($record) {
                    $in = strtotime($record->checked_in.' +0700');
                    $out = strtotime($record->checked_out.' +0700');
                    if ($in && $out && $out <= $now && max($start, $in) < min($end, $out)) {
                        $intervals[$id][] = [max($start, $in), min($end, $out)];
                    }
                }
                $result[$id]['minutes'] += max(0, $end - max($start, $until[$id] ?? 0)) / 60;
                $until[$id] = max($until[$id] ?? 0, $end);
                $result[$id]['hours'] = round($result[$id]['minutes'] / 60, 2);
            }
        }
        // Check-in order can differ from schedule order. Union clipped intervals per teacher.
        foreach ($intervals as $id => $pairs) {
            sort($pairs);
            $cursor = 0;
            foreach ($pairs as [$in, $out]) {
                $result[$id]['actual_seconds'] += max(0, $out - max($in, $cursor));
                $cursor = max($cursor, $out);
            }
        }
        return array_values($result);
    }
}
