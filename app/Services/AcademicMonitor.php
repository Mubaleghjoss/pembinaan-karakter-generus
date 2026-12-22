<?php

namespace App\Services;

use App\Models\Presensi;
use App\Models\Siswa;
use App\Models\TeacherScheduleSession;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class AcademicMonitor
{
    public function __construct(private KbmReport $report) {}

    public function month(Request $request, string $month): array
    {
        $start = CarbonImmutable::parse($month.'-01', 'Asia/Jakarta');
        $now = now('Asia/Jakarta');
        // Same published scope and provisional lesson links as the staff calendar.
        $rows = TeacherScheduleSession::query()
            ->leftJoin('kbm_lessons as lesson', 'lesson.session_id', '=', 'teacher_schedule_sessions.id')
            ->where('session_date', '>=', $start->toDateString())->where('session_date', '<', $start->addMonth()->toDateString())
            ->where('status', 'scheduled')->whereHas('period', fn ($q) => $q->where('status', 'published'))
            ->where(fn ($q) => $q->whereNotNull('lesson.id')->orWhere(fn ($legacy) => $legacy
                ->whereIn('rombel', ['smp', 'sma'])
                ->whereHas('assignments', fn ($a) => $a->where('role', 'main')->where('confirmation_status', '!=', 'declined'))))
            ->select('teacher_schedule_sessions.*', 'lesson.id as uuid', 'lesson.targets', 'lesson.minutes')
            ->with('assignments.teacher')->orderBy('session_date')->orderBy('start_time')->orderBy('rombel')
            ->get()->filter(fn ($row) => KbmGroups::grades($row->rombel))->values();
        $ids = $rows->pluck('uuid')->filter();
        $journals = DB::table('kbm_journals')->whereIn('lesson_id', $ids)->where('role', 'guru')->where('owner_type', 'user')
            ->orderBy('owner_id')->get(['lesson_id', 'entry'])->groupBy('lesson_id');
        $delivery = DB::table('kbm_deliveries')->whereIn('lesson_id', $ids)->get(['lesson_id','grade','pos','percent'])
            ->keyBy(fn ($d) => "$d->lesson_id:$d->grade:$d->pos");
        $sessions = $days = [];
        $counts = ['sessions'=>$rows->count(), 'journals'=>0, 'linked'=>$ids->count(), 'late'=>0, 'carry'=>0, 'missing'=>0];
        foreach ($rows as $row) {
            $date = $row->session_date->toDateString();
            $grades = KbmGroups::grades($row->rombel);
            $ended = $date.' '.KbmPlanner::clock($row->end_time) <= $now->toDateTimeString();
            if ($date <= $now->toDateString()) {
                foreach ($grades as $grade) {
                    $days[$date][$grade] = true;
                }
            }
            $statuses = $journals->get($row->uuid, collect())->map(fn ($j) => $this->status($j->entry));
            $counts['journals'] += (int) $statuses->isNotEmpty();
            $minutes = json_decode($row->minutes ?? 'null', true) ?: [];
            $targets = collect(json_decode($row->targets ?? '[]', true))->whereInStrict('grade', $grades);
            $plan = $actual = $actions = [];
            $partial = $unknown = false;
            foreach ($grades as $grade) {
                foreach ($minutes as $pos => $length) {
                    $label = "$grade / $pos";
                    $units = $targets->whereStrict('grade', $grade)->whereStrict('pos', $pos);
                    $plan[] = "$label ($length m): ".($units->isEmpty() ? 'Latihan' : $units->map(fn ($t) => $this->unit($t))->implode('; '));
                    $percent = $delivery->get("$row->uuid:$grade:$pos")?->percent;
                    $actual[] = $label.': '.($percent === null ? '—' : $percent.'%');
                    $partial = $partial || ($percent !== null && $percent < 100);
                    $unknown = $unknown || $percent === null;
                }
            }
            foreach ($targets as $target) {
                if (!isset($minutes[$target['pos'] ?? ''])) {
                    $plan[] = $target['grade'].' / referensi: '.$this->unit($target);
                }
            }
            if (!$minutes) {
                $actions[] = 'Data lama: rincian pos tidak tersedia';
            } elseif (!$targets->contains(fn ($t) => isset($minutes[$t['pos'] ?? '']))) {
                $counts['missing']++;
                $actions[] = 'Materi belum dipetakan · cek sesi latihan';
            }
            if (!$ended) {
                $actions[] = 'Belum berakhir';
            } elseif ($row->uuid) {
                if ($statuses->isEmpty() && $row->targets !== null) {
                    $actions[] = 'Jurnal terlambat';
                    $counts['late']++;
                }
                if ($unknown) {
                    $actions[] = 'Lengkapi laporan pos';
                }
                if ($partial || $statuses->intersect(['Sebagian', 'Tidak terlaksana'])->isNotEmpty()) {
                    $actions[] = 'Saran: bawa sisa materi ke sesi berikutnya';
                    $counts['carry']++;
                }
                if ($statuses->unique()->count() > 1 || $statuses->contains('Tidak terbaca')) {
                    $actions[] = 'Verifikasi jurnal';
                }
            }
            $teachers = $row->assignments->reject(fn ($a) => $a->confirmation_status === 'declined')
                ->map(fn ($a) => ($a->teacher?->publicDisplayName() ?? '—').' ('.$a->role.')');
            $sessions[] = ['url'=>route('staff.kbm.show', $row->uuid ?? KbmPlanner::lessonId($row->id)), 'cells'=>[
                $date.' '.substr($row->start_time, 0, 5).'–'.substr($row->end_time, 0, 5), strtoupper($row->rombel),
                $teachers->implode("\n") ?: '—', implode("\n", $plan) ?: '—', $statuses->implode(' / ') ?: '—',
                implode("\n", $actual) ?: '—', implode("\n", $actions) ?: '—',
            ]];
        }
        $filters = ['period'=>'month', 'date'=>$start->toDateString()];
        $report = $this->report->build($request, $filters, $rows, KbmTargets::GRADES, 'admin', $request->user('web'));
        $teachers = $progress = [];
        foreach ($report['duties'] as $duty) {
            $teachers[] = ['cells'=>[$duty['name'], round($duty['minutes'], 2),
                $duty['actual_seconds'] ? round($duty['actual_seconds'] / 60, 2) : '—']];
        }
        foreach ([...$report['grades'], $report['metrics']] as $grade) {
            $progress[] = ['url'=>route('staff.kbm.report', $filters + ['grade'=>$grade['grade'] ?? null]), 'cells'=>[
                $grade['grade'] ?? 'Total', $grade['possible'], $grade['assessed'], $grade['unassessed'],
                $grade['coverage'] === null ? '—' : round(100 * $grade['coverage'], 1).'%',
                $grade['mastery_mean'] === null ? '—' : round($grade['mastery_mean'], 2), $grade['remedial'], $grade['overdue'],
            ]];
        }
        $tables = [
            'sessions'=>['Sesi terbit', ['Waktu WIB','Rombel','Penugasan','Target per kelas / pos','Jurnal guru','Realisasi pos','Tindak lanjut'], $sessions],
            'teachers'=>['Beban guru', ['Guru','Rencana (menit)','Presensi aktual tercatat (menit)'], $teachers],
            'progress'=>['Perkembangan siswa', ['Kelas','Sasaran','Dinilai','Belum dinilai','Cakupan','Rerata / 5','Remedial','Tindak lanjut terlambat'], $progress],
            'attendance'=>['Presensi harian siswa', ['Tanggal','Kelas','Siswa aktif','Hadir','Terlambat','Izin','Sakit','Alpha','Belum tercatat'], $this->attendance($days)],
        ];
        return compact('month', 'tables', 'counts', 'filters') + ['asOf'=>$now->toDateTimeString()];
    }

    private function unit(array $target): string
    {
        $title = $target['title'] ?? '';
        $unit = $target['unit'] ?? $title;
        return KbmEvidence::display($title.($title === $unit ? '' : ': '.$unit));
    }

    private function status(string $ciphertext): string
    {
        // Never return the private notes, author, obstacles or follow-up text.
        try {
            $entry = json_decode(Crypt::decryptString($ciphertext), true);
            return match ($entry['realization_status'] ?? null) {
                'terlaksana'=>'Terlaksana', 'sebagian'=>'Sebagian', 'tidak_terlaksana'=>'Tidak terlaksana',
                default=>'Tidak terbaca',
            };
        } catch (DecryptException) {
            return 'Tidak terbaca';
        }
    }

    private function attendance(array $days): array
    {
        if (!$days) {
            return [];
        }
        $students = Siswa::active()->whereIn('school_grade', KbmTargets::GRADES)->pluck('school_grade', 'id');
        $sizes = $students->countBy();
        $records = Presensi::whereIntegerInRaw('siswa_id', $students->keys()->all())
            ->whereDate('tanggal', '>=', array_key_first($days))->whereDate('tanggal', '<=', array_key_last($days))
            ->orderBy('id')->get(['siswa_id','tanggal','status']);
        $byDay = $result = [];
        foreach ($records as $record) {
            $byDay[$record->tanggal->toDateString()][$students[$record->siswa_id]][$record->siswa_id] = $record->status;
        }
        foreach ($days as $date => $grades) {
            foreach ($grades as $grade => $_) {
                $values = $byDay[$date][$grade] ?? [];
                $totals = array_count_values($values);
                $size = $sizes->get($grade, 0);
                $result[] = ['cells'=>[$date, $grade, $size, $totals['hadir'] ?? 0, $totals['terlambat'] ?? 0,
                    $totals['izin'] ?? 0, $totals['sakit'] ?? 0, $totals['alpha'] ?? 0, $size - count($values)]];
            }
        }
        return $result;
    }
}
