<?php

namespace App\Http\Controllers;

use App\Services\AcademicMonitor;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AcademicMonitorController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user('web')?->isAdmin() && !auth('siswa')->check() && !auth('ortu')->check(), 403);
        $month = $request->query('month', max('2027-01', min('2027-12', now('Asia/Jakarta')->format('Y-m'))));
        $format = $request->query('format', 'html');
        abort_unless(is_string($month) && preg_match('/^2027-(0[1-9]|1[0-2])$/D', $month), 422);
        abort_unless(in_array($format, ['html', 'csv'], true), 422);
        $data = app(AcademicMonitor::class)->month($request, $month);
        $headers = ['Cache-Control'=>'private, no-store', 'X-Content-Type-Options'=>'nosniff'];
        if ($format === 'html') {
            return response()->view('academic.monitor', $data, 200, $headers);
        }

        return response()->streamDownload(function () use ($data) {
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            $write = static function (array $row) use ($out) {
                $cells = array_map(static function ($value) {
                    $text = preg_replace('/[\p{C}\p{Zl}\p{Zp}]+/u', ' ', (string) $value) ?? '';
                    return preg_match('/^[\s\p{Z}]*[=+@\-＝＋＠－]/u', $text) ? "'".$text : $text;
                }, $row);
                fputcsv($out, $cells, ',', '"', '', "\r\n");
            };
            $write(['Monitoring akademik', $data['month'], $data['asOf'].' WIB']);
            foreach ($data['tables'] as [$title, $head, $rows]) {
                $write([$title, ...$head]);
                foreach ($rows as $row) {
                    $write([$title, ...$row['cells']]);
                }
            }
            fclose($out);
        }, "monitor-akademik-$month.csv", $headers + ['Content-Type'=>'text/csv; charset=UTF-8']);
    }
}
