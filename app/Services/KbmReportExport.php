<?php

namespace App\Services;

use Dompdf\Dompdf;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class KbmReportExport
{
    public static function tables(array $data): array
    {
        $delivery = ['planned_grade_minutes'=>'Rencana','reported_grade_minutes'=>'Dilaporkan','delivered_grade_minutes'=>'Terlaksana'];
        $scores = ['possible'=>'Sasaran','assessed'=>'Dinilai','unassessed'=>'Belum','coverage'=>'Cakupan (%)','mastery_mean'=>'Rerata (1–5)',
            'rotation'=>'Rotasi','remedial'=>'Remedial','murojaah'=>'Deres hafalan','overdue'=>'Terlambat'];
        $grade = ['grade'=>'Kelas'];
        $all = [['grade'=>'Total'] + $data['metrics'], ...$data['grades']];
        $tables = [];
        foreach ([
            'Pengajaran (menit-kelas)' => [$all, $grade + $delivery],
            'Kelompok dan pos' => [$data['groups'], ['group'=>'Rombel','grade'=>'Kelas','pos'=>'Pos'] + $delivery],
            'Tugas terjadwal' => [$data['duties'], ['name'=>'Guru','minutes'=>'Menit','hours'=>'Jam']],
            'Kompetensi' => [$all, $grade + $scores],
            'Perkembangan siswa' => [$data['students'], ['name'=>'Nama'] + $grade + $scores],
            'Tindak lanjut' => [$data['details'], ['title'=>'Target','pos'=>'Pos','first'=>'Awal','last'=>'Akhir','rating'=>'Nilai','rated'=>'Sesi nilai','action'=>'Saran','due'=>'Batas','overdue'=>'Terlambat']],
        ] as $title => [$rows, $columns]) {
            if (!$rows) {
                continue;
            }
            $body = [];
            foreach ($rows as $row) {
                $cells = [];
                foreach ($columns as $key => $label) {
                    $v = $row[$key] ?? null;
                    $cells[] = $v === null ? '-' : match ($key) {
                        'coverage' => round(100 * $v, 2), 'mastery_mean','minutes','delivered_grade_minutes' => round($v, 2),
                        'title' => KbmEvidence::display($v),
                        'action' => KbmEvidence::label($v),
                        'pos' => ['quran'=>'Al-Quran','hadits'=>'Hadits','other'=>'Lainnya'][$v] ?? $v,
                        default => is_bool($v) ? ($v ? 'Ya' : 'Tidak') : $v,
                    };
                }
                $body[] = ['cells'=>$cells, 'student'=>$row['student'] ?? null];
            }
            $tables[$title] = ['head'=>array_values($columns),'body'=>$body];
        }
        $tasks = [];
        foreach ($data['details'] as $item) {
            foreach ($item['tasks'] ?? [] as $task) {
                $tasks[] = ['cells'=>[KbmEvidence::display($item['title']),KbmEvidence::label($task['kind']),$task['due'],$task['done'] ? 'Selesai' : 'Terbuka'],'student'=>null];
            }
        }
        if ($tasks) {
            $tables['Tugas tersimpan'] = ['head'=>['Target','Tugas','Batas','Status'],'body'=>$tasks];
        }
        $rubrics = [];
        foreach ($data['details'] as $item) {
            if ($r = $item['rubric'] ?? null) {
                $criteria = $item['rubric_guide']['criteria'] ?? [];
                $cells = [KbmEvidence::display($item['title'])];
                foreach (['accuracy'=>'Ketepatan','fluency'=>'Kelancaran','independence'=>'Kemandirian'] as $axis=>$label) {
                    $cells[] = KbmEvidence::display($criteria[$axis] ?? $label).': '.$r[$axis];
                }
                $rubrics[] = ['cells'=>$cells,'student'=>$item['student'] ?? null];
            }
        }
        if ($rubrics) {
            $tables['Rubrik'] = ['head'=>['Target','Ketepatan','Kelancaran','Kemandirian'],'body'=>$rubrics];
        }
        return $tables;
    }

    public function verified(array $card)
    {
        $s = $card['summary'];
        $tables = self::tables(['metrics'=>$s['student'],'students'=>[$s['student']], 'details'=>$s['details'],
            'grades'=>[], 'duties'=>[], 'groups'=>[]]);
        unset($tables['Pengajaran (menit-kelas)'], $tables['Kompetensi']);
        $heading = "Rapor KBM terverifikasi · $s[from] – $s[to]";
        $identity = $s['student']['name'].' · '.strtoupper(str_replace('_', ' ', $s['student']['grade'] ?? '-'));
        return $this->pdf($tables, $heading, 'rapor.pdf', [
            'identity' => $identity, 'version' => $card['version'], 'id' => $card['id'],
        ]);
    }

    private function pdf(array $tables, string $heading, string $filename, ?array $verified = null)
    {
        $pdf = new Dompdf();
        $pdf->setPaper('A4','landscape');
        $pdf->loadHtml(view('kbm.print',compact('tables','heading','verified'))->render(),'UTF-8');
        $pdf->render();
        return response($pdf->output(),200,['Cache-Control'=>'private, no-store','Content-Type'=>'application/pdf',
            'Content-Disposition'=>'attachment; filename="'.$filename.'"']);
    }

    public function download(array $data, string $format)
    {
        $tables = self::tables($data);
        $heading = "KBM $data[from] - $data[to] | Evaluasi $data[as_of] | Sesi tanpa pemetaan: $data[unmapped]";
        $headers = ['Cache-Control'=>'private, no-store'];
        if ($format === 'pdf') {
            return $this->pdf($tables, $heading, 'kbm.pdf');
        }
        return response()->streamDownload(function () use ($tables, $heading) {
            $book = new Spreadsheet();
            $sheet = $book->getActiveSheet();
            $sheet->setCellValue('A1', $heading);
            $line = 3;
            foreach ($tables as $title => $table) {
                $sheet->setCellValue('A'.$line++, $title);
                $sheet->fromArray($table['head'], null, 'A'.$line++);
                foreach ($table['body'] as $row) {
                    foreach ($row['cells'] as $i => $value) {
                        $sheet->setCellValueExplicit([$i+1,$line], $value, is_string($value) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
                    }
                    $line++;
                }
                $line++;
            }
            foreach (range('A','K') as $col) {
                $sheet->getColumnDimension($col)->setWidth($col === 'A' ? 40 : 18);
            }
            (new Xlsx($book))->save('php://output');
            $book->disconnectWorksheets();
        }, 'kbm.xlsx', $headers + ['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
