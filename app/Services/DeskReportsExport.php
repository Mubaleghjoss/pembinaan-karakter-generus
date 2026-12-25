<?php

namespace App\Services;

use Dompdf\Dompdf;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class DeskReportsExport
{
    public function download(string $month, string $format, array $tables)
    {
        $headers = ['Cache-Control'=>'private, no-store', 'X-Content-Type-Options'=>'nosniff'];
        $filename = 'laporan-operasional-'.$month;
        $size = array_sum(array_map(fn ($table) => count($table['rows']), $tables));
        abort_if($size > ($format === 'pdf' ? 600 : 10000), 422, 'Laporan terlalu besar. Unduh per bagian atau pilih Excel.');
        if ($format === 'pdf') {
            $pdf = new Dompdf(['isRemoteEnabled'=>false, 'isPhpEnabled'=>false, 'isJavascriptEnabled'=>false]);
            $pdf->setPaper('A4','landscape');
            $pdf->loadHtml(view('desk.reports.pdf', compact('month','tables'))->render(), 'UTF-8');
            $pdf->render();
            return response($pdf->output(), 200, $headers + ['Content-Type'=>'application/pdf',
                'Content-Disposition'=>'attachment; filename="'.$filename.'.pdf"']);
        }

        return response()->streamDownload(function () use ($tables, $month) {
            $book = new Spreadsheet();
            try {
                foreach (array_values($tables) as $i => $table) {
                    $sheet = $i ? $book->createSheet() : $book->getActiveSheet();
                    $sheet->setTitle($table['title']);
                    $sheet->setCellValue('A1', $table['title'].' · '.$month.' WIB');
                    $sheet->setCellValue('A2', $table['summary']);
                    $sheet->fromArray($table['head'], null, 'A4');
                    $sheet->freezePane('A5');
                    $sheet->getStyle('A4:'.$sheet->getHighestColumn().'4')->getFont()->setBold(true);
                    foreach ($table['head'] as $col => $label) {
                        $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col+1))->setWidth($col === 0 ? 42 : 25);
                    }
                    foreach ($table['rows'] as $line => $row) {
                        foreach ($row['cells'] as $col => $value) {
                            $sheet->setCellValueExplicit([$col+1,$line+5], $value,
                                is_int($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                        }
                    }
                }
                (new Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, $filename.'.xlsx', $headers + ['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
