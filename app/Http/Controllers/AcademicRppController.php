<?php

namespace App\Http\Controllers;

use App\Services\KbmTargets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

final class AcademicRppController extends Controller
{
    private const LABELS = ['quran' => 'Al-Qur’an', 'hadits' => 'Hadits', 'other' => 'Materi lain'];

    public function index(Request $request, string $id): Response
    {
        // Use the same owner/portal checks, immutable slots and piece IDs as the KBM review.
        abort_unless($request->user('web')?->isAdmin(), 403);
        $plan = app(KbmWebController::class)->preview($request, $id)['data'];
        $sessions = collect($plan['sessions']);
        $dates = $sessions->pluck('date')->unique()->sort()->values()->all();
        $rombels = $sessions->pluck('rombel')->unique()->sort()->values()->all();
        $grades = KbmTargets::GRADES;
        $validator = Validator::make($request->query(), [
            'date' => ['nullable', 'string', Rule::in($dates)],
            'rombel' => ['nullable', 'string', Rule::in($rombels)],
            'grade' => ['nullable', 'string', Rule::in($grades)],
            'format' => ['nullable', 'string', 'in:csv,print'],
        ]);
        abort_if($validator->fails(), 422);
        $filters = $validator->validated();
        $date = $filters['date'] ?? null;
        $grade = $filters['grade'] ?? null;
        $rombel = $filters['rombel'] ?? null;
        $format = $filters['format'] ?? null;
        $calendar = [];
        $rows = [];
        $gaps = [];
        foreach ($plan['gaps'] as $gap) {
            $gaps[explode(': ', $gap, 2)[0]][] = $gap;
        }
        foreach ($sessions as $session) {
            if (($rombel && $rombel !== $session['rombel']) || ($grade && !in_array($grade, $session['grades'], true))) {
                continue;
            }
            $day = $session['date'];
            $slot = $day.' '.$session['rombel'];
            if (count($session['positions'] ?? []) === 1) {
                $slot .= ' '.$session['positions'][0]['pos'];
            }
            $issues = array_merge($gaps[$slot] ?? [], $gaps[$session['slot']] ?? []);
            $row = $this->lesson($session, $grade, $issues);
            $calendar[$day] ??= ['total' => 0, 'ready' => 0, 'targeted' => 0];
            $calendar[$day]['total']++;
            $calendar[$day]['ready'] += (int) !$row['issues'];
            $calendar[$day]['targeted'] += (int) $row['targeted'];
            if (!$date || $day === $date) {
                $rows[] = $row;
            }
        }
        ksort($calendar);
        if ($format === 'csv') {
            return $this->csv($plan['semester'], $rows);
        }

        return response()->view('academic.rpp', compact('plan', 'id', 'dates', 'grades', 'rombels', 'date', 'grade', 'rombel', 'calendar', 'rows', 'format'))
            ->header('Cache-Control', 'private, no-store');
    }

    private function lesson(array $session, ?string $grade, array $issues): array
    {
        $blocks = [];
        $targeted = false;
        if (empty($session['teacher'])) {
            $issues[] = 'Guru belum tersedia';
        }
        if (empty($session['room']['name'])) {
            $issues[] = 'Ruang belum tercatat';
        }
        foreach ($session['positions'] ?? [] as $position) {
            $pos = $position['pos'];
            $review = $position['review_grades'];
            if ($grade) {
                $review = array_intersect($review, [$grade]);
            }
            $blocks[$pos] = ['label' => self::LABELS[$pos], 'minutes' => $position['minutes'], 'review' => $review, 'units' => []];
            if ($review) {
                $issues[] = self::LABELS[$pos].': latihan tanpa target baru';
            }
        }
        if (!$blocks) {
            $issues[] = 'Pembagian waktu belum tersedia';
        }
        foreach ($session['targets'] ?? [] as $unit) {
            if ($grade && $grade !== $unit['grade']) {
                continue;
            }
            $pos = $unit['pos'] ?? '';
            if (!isset($blocks[$pos])) {
                $blocks[$pos] = ['label' => self::LABELS[$pos] ?? 'Referensi tanpa pos', 'minutes' => null, 'review' => [], 'units' => []];
                $issues[] = 'Materi tanpa alokasi pos';
            } elseif (isset($unit['key'], $blocks[$pos]['minutes'])) {
                $targeted = true;
            }
            $ref = $unit['reference'] ?? null;
            $unit['source'] = $ref ? "Manual (belum diverifikasi): {$ref['source']} · {$ref['context']} · {$ref['type']} {$ref['from']}–{$ref['to']}" : 'Rujukan belum diisi';
            $unit['share'] = isset($unit['portion']) ? ($unit['portion'][1] - $unit['portion'][0]).'/'.$unit['portion'][2] : 'Tidak tercatat';
            $blocks[$pos]['units'][] = $unit;
        }
        if (!$targeted) {
            $issues[] = 'Belum ada target teralokasi';
        }
        $status = $issues ? 'Perlu ditinjau' : 'Siap secara struktur';
        return compact('session', 'status', 'issues', 'blocks', 'targeted');
    }

    private function csv(int $semester, array $rows): Response
    {
        return response()->streamDownload(function () use ($semester, $rows) {
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            $write = static function (array $cells) use ($out) {
                $safe = array_map(static function ($value) {
                    $text = preg_replace('/[\p{Cc}]+/u', ' ', (string) $value);
                    return preg_match('/^[\p{Z}\p{Cf}]*[=+@\-＝＋＠－]/u', $text) ? "'".$text : $text;
                }, $cells);
                fputcsv($out, $safe, ',', '"', '', "\r\n");
            };
            $write(['Semester', 'Tanggal', 'Mulai WIB', 'Selesai WIB', 'Rombel', 'Guru', 'Ruang', 'Kapasitas', 'Kesiapan', 'Catatan', 'Pos', 'Menit pos (tidak dijumlah per materi)', 'Kelas', 'Target', 'Materi', 'Porsi', 'Rujukan target']);
            foreach ($rows as $row) {
                $s = $row['session'];
                $base = [$semester, $s['date'], $s['start_time'], $s['end_time'], $s['rombel'], $s['teacher'] ?? '', $s['room']['name'] ?? '', $s['room']['capacity'] ?? '', $row['status'], implode('; ', $row['issues'])];
                foreach ($row['blocks'] ?: [['label' => 'Tanpa pos', 'minutes' => '', 'units' => [], 'review' => []]] as $block) {
                    $prefix = [...$base, $block['label'], $block['minutes']];
                    foreach ($block['units'] as $unit) {
                        $write([...$prefix, $unit['grade'], $unit['title'], $unit['unit'], $unit['share'], $unit['source']]);
                    }
                    if ($block['review'] || !$block['units']) {
                        $write([...$prefix, implode(', ', $block['review']), '', $block['review'] ? 'Latihan tanpa target baru' : '', '', '']);
                    }
                }
            }
            fclose($out);
        }, "rpp-semester-$semester.csv", ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}
