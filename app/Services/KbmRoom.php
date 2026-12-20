<?php

namespace App\Services;

use App\Models\Presensi;
use App\Models\Siswa;
use App\Models\TeacherScheduleSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class KbmRoom
{
    public function roster(Request $request, string $role, array $grades, int $actorId)
    {
        $query = Siswa::active()->whereIn('school_grade', $grades);
        if ($role === 'teacher') {
            $query->assignedTo($actorId);
        } elseif ($role === 'siswa') {
            $query->whereKey($actorId);
        }
        if ($request->isMethod('put')) {
            $query->lockForUpdate();
        }
        return $query->orderBy('nama')->get(['id', 'nama', 'school_grade'])
            ->filter(fn ($s) => in_array($s->school_grade, $grades, true))
            ->keyBy(fn ($s) => hash_hmac('sha256', 'kbm:siswa:'.$s->id, app('encrypter')->getKey()));
    }

    private function started(TeacherScheduleSession $row): bool
    {
        return now('Asia/Jakarta')->format('Y-m-d H:i:s') >= $row->session_date->toDateString().' '.KbmPlanner::clock($row->start_time);
    }

    private function grades(TeacherScheduleSession $row, array $grades): array
    {
        return array_values(array_intersect($grades, KbmGroups::grades($row->rombel)));
    }

    public function save(Request $request, TeacherScheduleSession $row): array
    {
        abort_unless($this->started($row), 409, 'Sesi belum dimulai.');
        $grades = $this->grades($row, KbmTargets::GRADES);
        $action = $request->validate(['action' => 'required|string|in:delivery,assessment,presence,remedial,complete'])['action'];
        $rules = ['action' => 'required'] + match ($action) {
            'delivery' => [
                'grade' => 'required|string|in:'.implode(',', $grades),
                'pos' => 'required|string|in:quran,hadits,other', 'percent' => 'required|integer|between:0,100',
                'notes' => 'nullable|string|max:2000', 'handover' => 'nullable|string|max:2000',
            ],
            'assessment' => ['student' => 'required|string|size:64', 'target' => 'required|string|size:64',
                'verified' => 'required|accepted', 'rating' => 'present|nullable|integer|between:1,5',
                'rubric'=>'sometimes|array:accuracy,fluency,independence|size:3','rubric.*'=>'required|integer|between:1,5'],
            'remedial','complete' => ['student'=>'required|string|size:64','target'=>'required|string|size:64',
                'assessment'=>'required|string|size:64'] + ($action === 'complete' ? ['task'=>'required|uuid'] : []),
            'presence' => ['student' => 'required|string|size:64', 'status' => 'required|string|in:hadir,terlambat,izin,sakit,alpha'],
        };
        if (array_diff(array_keys($request->all()), array_keys($rules))) {
            throw ValidationException::withMessages(['action' => 'Hanya satu entri per permintaan.']);
        }
        $input = $request->validate($rules);
        $actor = $request->user()->id;
        $base = ['lesson_id' => $row->uuid, 'guru_id' => $actor, 'created_at' => now(), 'updated_at' => now()];
        if ($action === 'delivery') {
            abort_unless(isset(json_decode($row->minutes, true)[$input['pos']]), 404);
            $values = array_intersect_key($input, array_flip(['grade', 'pos', 'percent']));
            foreach (['notes', 'handover'] as $field) {
                $values[$field] = isset($input[$field]) ? Crypt::encryptString($input[$field]) : null;
            }
            DB::table('kbm_deliveries')->upsert([$base + $values], ['lesson_id', 'grade', 'pos'],
                ['percent', 'notes', 'handover', 'guru_id', 'updated_at']);
        } else {
            $student = $this->roster($request, 'guru', $grades, $actor)->get($input['student']);
            abort_unless($student, 404);
            if ($action === 'presence') {
                $date = $row->session_date->toDateString();
                abort_unless($date === now('Asia/Jakarta')->toDateString(), 409, 'Hanya presensi hari ini.');
                abort_if(Presensi::where('siswa_id', $student->id)->whereDate('tanggal', $date)->lockForUpdate()->exists(), 409, 'Presensi sudah ada.');
                try {
                    Presensi::create(['siswa_id' => $student->id, 'tanggal' => $date, 'status' => $input['status'],
                        'is_verified' => true, 'verified_by' => $actor, 'verified_at' => now(),
                        'metadata' => ['source' => 'kbm', 'lesson' => $row->uuid]]);
                } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                    abort(409, 'Presensi sudah ada.');
                }
            } else {
                $target = collect(json_decode($row->targets, true))->first(fn ($t) => $t['grade'] === $student->school_grade
                    && ($t['key'] ?? null) === $input['target']);
                abort_unless($target, 404);
                if ($action === 'assessment' && ($input['verified'] !== true || ($input['rating'] !== null && ! is_int($input['rating'])))) {
                    throw ValidationException::withMessages(['rating' => 'Verifikasi nilai 1–5.']);
                }
                app(KbmEvidence::class)->save($input, $base + ['siswa_id'=>$student->id], $target, $row->session_date->toDateString());
            }
        }
        return $input;
    }

    public function report(Request $request, TeacherScheduleSession $row, string $role, array $grades, int $actorId): array
    {
        $grades = $this->grades($row, $grades);
        $roster = $this->roster($request, $role, $grades, $actorId);
        $targets = collect(json_decode($row->targets, true))->whereInStrict('grade', $grades)->filter(fn ($t) => isset($t['key']));
        $minutes = json_decode($row->minutes, true);
        $positions = KbmTargets::positions($minutes, $targets->all(), $grades);
        $date = $row->session_date->toDateString();
        $attendance = Presensi::whereDate('tanggal', $date)->whereIn('siswa_id', $roster->pluck('id'))->pluck('status', 'siswa_id');
        $delivery = DB::table('kbm_deliveries')->where('lesson_id', $row->uuid)->whereIn('grade', $grades)->get()
            ->keyBy(fn ($d) => $d->grade.':'.$d->pos);
        $staff = in_array($role, ['guru', 'admin'], true);
        $previous = [];
        if ($staff) {
            $prior = DB::table('kbm_lessons as l')->join('teacher_schedule_sessions as s', 'l.session_id', '=', 's.id')
                ->join('teacher_schedule_periods as p', 's.period_id', '=', 'p.id')->where('p.status', 'published')
                ->where('s.status', 'scheduled')->whereDate('s.session_date', '<', $date)
                ->orderByDesc('s.session_date')->get(['l.id','l.minutes','s.rombel']);
            $sources = [];
            foreach ($prior as $lesson) {
                foreach (array_intersect($grades, KbmGroups::grades($lesson->rombel)) as $grade) {
                    foreach (array_intersect_key($minutes, json_decode($lesson->minutes ?? '{}', true)) as $pos => $_) {
                        $sources[$grade.':'.$pos] ??= $lesson->id;
                    }
                }
            }
            if ($sources) {
                $previous = DB::table('kbm_deliveries')->whereIn('lesson_id', array_unique(array_values($sources)))->whereIn('grade', $grades)
                    ->whereNotNull('handover')->get()->filter(fn ($d) => ($sources[$d->grade.':'.$d->pos] ?? null) === $d->lesson_id)
                    ->values()->map(fn ($d) => ['grade' => $d->grade, 'pos' => $d->pos,
                        'handover' => Crypt::decryptString($d->handover)])->all();
            }
        }
        $deliveries = $students = [];
        $delivered = $reported = $possible = $assessed = $points = 0;
        foreach ($grades as $grade) {
            foreach ($positions as $position) {
                $pos = $position['pos'];
                $d = $delivery->get("$grade:$pos");
                $deliveries[] = compact('grade', 'pos') + ['percent' => $d?->percent] + ($staff ? [
                    'notes' => $d?->notes ? Crypt::decryptString($d->notes) : null,
                    'handover' => $d?->handover ? Crypt::decryptString($d->handover) : null,
                ] : []);
                if ($d) {
                    $reported += $minutes[$pos];
                    $delivered += $minutes[$pos] * $d->percent / 100;
                }
            }
        }
        $sessions = TeacherScheduleSession::where('status', 'scheduled')
            ->where('session_date', '>=', '2027-01-01')->whereDate('session_date', '<=', $date)
            ->whereHas('period', fn ($q) => $q->where('status', 'published'));
        if ($role === 'guru') {
            $sessions->whereHas('assignments', fn ($q) => $q->where('teacher_profile_id', $request->user()->teacherProfile->id)
                ->where('confirmation_status', '!=', 'declined'));
        }
        $history = DB::table('kbm_assessments as a')->join('kbm_lessons as l', 'a.lesson_id', '=', 'l.id')
            ->whereIn('l.session_id', $sessions->select('id'))->whereIn('a.siswa_id', $roster->pluck('id'))
            ->whereIn('a.target', $targets->pluck('key')->unique())->orderBy('a.id')
            ->get(['a.id','a.rubric','a.siswa_id', 'a.target', 'a.lesson_id', 'a.rating', 'a.created_at']);
        $tasks = app(KbmEvidence::class)->tasks($history->pluck('id')->all());
        $history = $history->groupBy(['siswa_id','target']);
        foreach ($roster as $student => $s) {
            $ratings = [];
            foreach ($targets->where('grade', $s->school_grade)->uniqueStrict('key') as $t) {
                $attempts = $history->get($s->id)?->get($t['key']) ?? collect();
                $current = $attempts->last(fn ($a) => $a->lesson_id === $row->uuid);
                $rating = $current?->rating;
                $possible++;
                if ($rating !== null) {
                    $assessed++;
                    $points += $rating;
                }
                $ratings[] = ['target' => $t['key'], 'rating' => $rating,
                    'assessment'=>$rating ? KbmEvidence::key($current->id) : null,
                    'rubric'=>json_decode($current?->rubric ?? 'null',true), 'tasks'=>$tasks->get($current?->id, []),
                    'history' => $attempts->map(fn ($a) => [
                    'lesson' => $a->lesson_id, 'rating' => $a->rating, 'at' => \Carbon\CarbonImmutable::parse($a->created_at)->toIso8601String(),
                ])->values()->all()];
            }
            $students[] = compact('student', 'ratings') + ['name' => $s->nama, 'grade' => $s->school_grade, 'presence' => $attendance->get($s->id)];
        }
        return compact('positions', 'deliveries', 'students') + ['targets' => $targets->map([KbmAcademic::class,'present'])->values()->all(),
            'can_write' => $role === 'guru' && $this->started($row),
            'metrics' => ['planned_grade_minutes' => array_sum($minutes) * count($grades), 'reported_grade_minutes' => $reported,
                'delivered_grade_minutes' => $delivered, 'possible' => $possible, 'assessed' => $assessed,
                'coverage' => $possible ? $assessed / $possible : null, 'mastery_mean' => $assessed ? $points / $assessed : null],
        ] + ($staff ? ['previous' => $previous] : []);
    }
}
