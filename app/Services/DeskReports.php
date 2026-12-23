<?php

namespace App\Services;

use App\Models\PamongPresensi;
use App\Models\Presensi;
use App\Models\Siswa;
use App\Models\SiswaKarakterChecklist;
use App\Models\TeacherProfile;
use App\Models\TeacherScheduleSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class DeskReports
{
    private array $tables = [];
    private array $actions = [];
    private string $from;
    private string $until;
    private CarbonImmutable $now;

    public function build(CarbonImmutable $first): array
    {
        $this->tables = $this->actions = [];
        $this->now = CarbonImmutable::now(DeskAttendance::ZONE);
        $this->from = $first->toDateString();
        $this->until = $first->addMonth()->toDateString();
        $this->people();
        $this->schedule();
        $this->followups();
        $this->table('actions', 'Tindak lanjut', ['Tanggal', 'Perlu perhatian', 'Rincian'], $this->actions,
            count($this->actions).' perlu ditinjau');

        return $this->tables;
    }

    private function table(string $key, string $title, array $head, array $rows, string $summary): void
    {
        $this->tables[$key] = compact('title', 'head', 'rows', 'summary');
    }

    // Only cells enter downloads. Internal navigation is never copied into exported files.
    private function row(array $cells, string $url, ?string $attendance = null): array
    {
        return compact('cells', 'url', 'attendance');
    }

    private function person(string $type, string $name): string
    {
        return route('desk.people', ['type'=>$type, 'q'=>mb_substr($name, 0, 60)]);
    }

    private function calendar(string $date): string
    {
        return route('desk.calendar', ['month'=>substr($date, 0, 7), 'date'=>$date]);
    }

    private function people(): void
    {
        $daily = Presensi::where('tanggal', '>=', $this->from)->where('tanggal', '<', $this->until)
            ->selectRaw('siswa_id, status, count(*) as total')->groupBy('siswa_id', 'status')->get()->groupBy('siswa_id');
        $staff = User::whereHas('role', fn ($q) => $q->where('name', User::ROLE_TEACHER))
            ->where('status', 'active')->orderBy('name')->orderBy('id')->get(['id', 'name'])
            ->each(function (User $pamong) {
                if (blank($pamong->name)) {
                    $pamong->name = 'Pamong #'.$pamong->id;
                }
            })->keyBy('id');
        $students = Siswa::where(fn ($q) => $q->where(fn ($s) => $s->active())->orWhereIntegerInRaw('id', $daily->keys()->all()))
            ->with('pamongAssignments:id,siswa_id,pamong_id')->orderBy('nama')->orderBy('id')
            ->get(['id','nama','is_active','status']);
        $rows = $coverage = [];
        $active = $covered = $present = $late = 0;
        foreach ($students as $student) {
            $days = $daily->get($student->id, collect())->pluck('total', 'status');
            $onTime = (int) $days->get('hadir', 0);
            $delayed = (int) $days->get('terlambat', 0);
            $late += $delayed;
            $present += $onTime + $delayed;
            $url = $this->person('generus', $student->nama);
            $names = 'Nonaktif';
            if ($student->is_active && $student->status === 'active') {
                $active++;
                $assigned = $staff->only($student->pamongAssignments->pluck('pamong_id')->all());
                $names = $assigned->pluck('name')->implode(', ') ?: 'Belum ada';
                if ($assigned->isEmpty()) {
                    $this->actions[] = $this->row(['Saat ini', 'Tanpa Pamong aktif', $student->nama], $url);
                } else {
                    $covered++;
                    foreach ($assigned as $pamong) {
                        $coverage[$pamong->id][] = $student->id;
                    }
                }
            }
            $rows[] = $this->row([$student->nama, $onTime, $delayed, (int) $days->get('izin', 0), (int) $days->get('sakit', 0),
                $days->except(['hadir','terlambat','izin','sakit'])->sum(), $names], $url);
        }
        $this->table('generus', 'Presensi harian Generus', ['Generus','Hadir','Terlambat','Izin','Sakit','Lainnya','Pamong saat ini'],
            $rows, "$present kehadiran termasuk $late terlambat");

        $presence = PamongPresensi::where('tanggal', '>=', $this->from)->where('tanggal', '<', $this->until)
            ->whereIn('status', ['hadir','terlambat'])->groupBy('user_id')->selectRaw('user_id, count(*) as total')->pluck('total','user_id');
        $verified = SiswaKarakterChecklist::where('verified_at', '>=', $this->from)->where('verified_at', '<', $this->until)
            ->groupBy('verified_by')->selectRaw('verified_by, count(*) as total')->pluck('total','verified_by');
        $rows = [];
        foreach ($staff as $user) {
            $rows[] = $this->row([$user->name, count($coverage[$user->id] ?? []), (int) $presence->get($user->id, 0),
                (int) $verified->get($user->id, 0)], $this->person('pamong', $user->name));
        }
        $this->table('pamong', 'Cakupan Pamong', ['Pamong aktif','Binaan aktif','Kehadiran','Verifikasi tugas PKG'], $rows,
            "$covered dari $active Generus aktif didampingi saat ini");
    }

    private function schedule(): void
    {
        $sessions = TeacherScheduleSession::where('status','scheduled')->whereHas('period', fn ($q) => $q->where('status','published'))
            ->where('session_date','>=',$this->from)->where('session_date','<',$this->until)
            ->with('assignments:id,session_id,teacher_profile_id,role,confirmation_status')->orderBy('session_date')->orderBy('start_time')
            ->get(['id','rombel','session_date','start_time','end_time']);
        $lessons = DB::table('kbm_lessons')->whereIntegerInRaw('session_id', $sessions->modelKeys())->pluck('id','session_id');
        $journals = DB::table('kbm_journals')->whereIn('lesson_id', $lessons)->where('role','guru')->where('owner_type','user')
            ->get(['lesson_id','owner_id'])->groupBy('lesson_id');
        $teachers = TeacherProfile::where('is_active', true)->orWhereIntegerInRaw('id', $sessions->flatMap->assignments->pluck('teacher_profile_id')->all())
            ->orderBy('name')->get(['id','name','user_id','monthly_limit'])->keyBy('id');
        $records = DB::table('desk_attendance_entries as e')->join('desk_attendance_rules as r','r.id','=','e.rule_id')
            ->where('e.captured_at','>=',$this->from)->where('e.captured_at','<',$this->until)
            ->selectRaw('r.source_key, e.status, e.method, count(*) as total')->groupBy('r.source_key','e.status','e.method')
            ->orderBy('r.source_key')->get()->groupBy('source_key');
        $rows = $work = $titles = [];
        $missing = 0;
        foreach ($sessions as $session) {
            $date = $session->session_date->toDateString();
            $title = 'KBM '.strtoupper($session->rombel).' '.substr($session->start_time, 0, 5);
            $key = 'kbm:'.$session->id;
            $titles[$key] = $date.' '.$title;
            $url = $this->calendar($date);
            $lesson = $lessons->get($session->id);
            $authors = $journals->get($lesson, collect())->pluck('owner_id');
            $ended = $date.' '.KbmPlanner::clock($session->end_time) <= $this->now->toDateTimeString();
            $main = false;
            $names = [];
            foreach ($session->assignments as $assignment) {
                $id = $assignment->teacher_profile_id;
                $teacher = $teachers->get($id);
                if (!$teacher) continue;
                $work[$id] ??= ['main'=>0, 'backup'=>0, 'declined'=>0, 'written'=>0, 'missing'=>0];
                if ($assignment->confirmation_status === 'declined') {
                    $work[$id]['declined']++;
                    continue;
                }
                $primary = $assignment->role === 'main';
                $main = $main || $primary;
                $work[$id][$primary ? 'main' : 'backup']++;
                $written = $teacher->user_id && $authors->contains($teacher->user_id);
                $work[$id]['written'] += (int) $written;
                $work[$id]['missing'] += (int) ($primary && $lesson && $ended && !$written);
                $names[] = $teacher->name.($primary ? '' : ' (cadangan)');
            }
            if (!$main) {
                $this->actions[] = $this->row([$date, 'Periksa guru utama', $title], $url);
            }
            $late = $lesson && $ended && $authors->isEmpty();
            if ($late) {
                $missing++;
                $this->actions[] = $this->row([$date, 'Jurnal terlambat', $title.' · '.implode(', ', $names)], $url);
            }
            $eligible = KbmGroups::grades($session->rombel) && ($lesson || ($main && in_array($session->rombel, ['smp','sma'], true)));
            $rows[] = $this->row([$date, $title, implode(', ', $names) ?: 'Tanpa guru',
                !$lesson ? 'Belum tertaut' : ($late ? 'Terlambat' : ($authors->count().' jurnal')), (int) $records->get($key, collect())->sum('total')],
                $url, $eligible ? route('desk.attendance', ['source'=>'kbm','id'=>$session->id]) : null);
        }
        $this->table('kbm','Sesi KBM',['Tanggal','Sesi','Guru','Jurnal','Presensi'], $rows, count($rows)." sesi terbit · $missing tanpa jurnal setelah selesai");
        $rows = [];
        $total = $written = 0;
        foreach ($teachers as $teacher) {
            $w = $work[$teacher->id] ?? [];
            $total += ($w['main'] ?? 0) + ($w['backup'] ?? 0);
            $written += $w['written'] ?? 0;
            $rows[] = $this->row([$teacher->name, $w['main'] ?? 0, $w['backup'] ?? 0, $w['declined'] ?? 0, $teacher->monthly_limit ?? '-',
                $w['written'] ?? 0, $w['missing'] ?? 0], $this->person('guru', $teacher->name));
        }
        $this->table('guru','Beban dan jurnal Guru',['Guru','Utama','Cadangan','Menolak','Batas bulanan','Jurnal pribadi','Utama belum menulis'],
            $rows, "$total tugas selain penolakan · $written jurnal oleh guru tertugas");

        $events = DB::table('kbm_activities')->whereIn('type',['pkg_monthly','extra_activity'])->whereNull('cancelled_at')
            ->where('date','>=',$this->from)->where('date','<',$this->until)->orderBy('date')->orderBy('start_time')
            ->get(['id','type','date','title','start_time','audiences','grade']);
        $rows = [];
        foreach ($events as $event) {
            $key = 'activity:'.$event->id;
            $titles[$key] = $event->date.' '.$event->title;
            $eligible = in_array('siswa', json_decode($event->audiences, true) ?: [], true)
                && ($event->grade === null || in_array($event->grade, KbmTargets::GRADES, true));
            $rows[] = $this->row([$event->date, substr($event->start_time,0,5), $event->type === 'pkg_monthly' ? 'PKG bulanan' : 'Tambahan',
                $event->title, (int) $records->get($key, collect())->sum('total')], $this->calendar($event->date),
                $eligible ? route('desk.attendance', ['source'=>'activity','id'=>$event->id]) : null);
        }
        $this->table('activity','Kegiatan PKG',['Tanggal','Mulai','Jenis','Kegiatan','Presensi'], $rows,
            $events->where('type','pkg_monthly')->count().' PKG bulanan · '.$events->where('type','extra_activity')->count().' tambahan');
        $rows = [];
        $total = $late = 0;
        foreach ($records as $key => $group) {
            [$source, $id] = explode(':', $key, 2);
            $total += $group->sum('total');
            $late += $delayed = (int) $group->where('status','terlambat')->sum('total');
            $rows[] = $this->row([$titles[$key] ?? 'Sumber di luar jadwal aktif', (int) $group->sum('total'), $delayed,
                (int) $group->where('method','manual')->sum('total'), (int) $group->where('method','qr')->sum('total'),
                (int) $group->where('method','face')->sum('total')], route('desk.attendance', compact('source','id')));
        }
        $this->table('attendance','Presensi per sesi',['Sumber','Total','Terlambat','Manual','QR','Wajah'], $rows,
            "$total catatan termasuk $late terlambat");
    }

    private function followups(): void
    {
        $tasks = DB::table('kbm_followups as f')->join('kbm_assessments as a','a.id','=','f.assessment_id')
            ->join('siswa as s','s.id','=','a.siswa_id')->whereNull('f.completed_at')->whereNotNull('a.rating')
            ->where('f.due','>=',$this->from)->where('f.due','<',min($this->until, $this->now->toDateString()))
            ->whereNotExists(fn ($q) => $q->from('kbm_assessments as newer')->whereColumn('newer.lesson_id','a.lesson_id')
                ->whereColumn('newer.siswa_id','a.siswa_id')->whereColumn('newer.target','a.target')->whereColumn('newer.id','>','a.id'))
            ->orderBy('f.due')->get(['f.due','s.nama','f.kind']);
        foreach ($tasks as $task) {
            $this->actions[] = $this->row([$task->due, 'Lewat tenggat · '.KbmEvidence::label($task->kind), $task->nama],
                $this->person('generus', $task->nama));
        }
    }
}
