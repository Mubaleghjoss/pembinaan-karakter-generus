<?php

namespace App\Services;

use App\Models\Materi;
use App\Models\MateriFolder;
use App\Models\MateriTarget;
use App\Support\MateriFolderTree;
use Illuminate\Validation\ValidationException;

final class KbmTargets
{
    public const GRADES = ['smp_7', 'smp_8', 'smp_9', 'sma_10', 'sma_11', 'sma_12'];
    public const DEFAULTS = ['quran' => 30, 'hadits' => 30, 'other' => 30];

    public function catalog(): array
    {
        $tree = app(MateriFolderTree::class);
        $ids = $tree->groupIds('PPG');
        if (! $ids || ! MateriFolder::active()->whereKey($ids[0])->exists()) {
            return [];
        }
        $items = [];
        foreach (Materi::active()->whereIn('materi_folder_id', $tree->folderAndDescendantIds($ids[0]))
            ->orderBy('judul')->orderBy('id')->get() as $item) {
            $id = hash_hmac('sha256', 'kbm:ppg:'.$item->id, config('app.key'));
            $pages = $item->rpp_is_enabled && $item->isRppPublished() && $item->rpp_total_pages > 0;
            $items[$id] = [
                'id' => $id, 'title' => $item->judul,
                'start_page' => $pages ? max(1, $item->rpp_start_page) : null,
                'end_page' => $pages ? $item->rpp_total_pages : null,
            ];
        }
        return $items;
    }

    private function position(string $category): ?string
    {
        return match ($category) {
            'bacaan_makna_al_quran', 'makna_al_quran' => 'quran',
            'makna_al_hadits' => 'hadits',
            'hafalan', 'tulis_arab', 'tajwid', 'hafalan_dalil', 'hafalan_surat', 'doa_harian',
            'keilmuan_kefahaman', 'materi_akhlaq', 'materi_kemandirian', 'praktek_ibadah' => 'other',
            default => null,
        };
    }

    public function calendar(array $settings, array $days): array
    {
        $dates = array_map(fn ($day) => $day->toDateString(), $days);
        $calendar = array_fill_keys($dates, $settings['minutes'] ?? self::DEFAULTS);
        foreach ($settings['overrides'] ?? [] as $override) {
            $date = $override['date'];
            if (! isset($calendar[$date]) || isset($seen[$date])) {
                throw ValidationException::withMessages(['overrides' => 'Tanggal ganda atau di luar jadwal.']);
            }
            $seen[$date] = true;
            $calendar[$date] = $override['minutes'];
        }
        foreach ([$settings['minutes'] ?? self::DEFAULTS, ...array_values($calendar)] as $minutes) {
            if (array_sum($minutes) !== 90 || array_diff_key(self::DEFAULTS, $minutes)) {
                throw ValidationException::withMessages(['minutes' => 'Tiga pos wajib berjumlah 90 menit.']);
            }
        }
        return $calendar;
    }

    // One target per source competency, not per sentence, page or meeting.
    public function distribute(array $settings, array $calendar, array &$gaps): array
    {
        $targets = MateriTarget::active()->forSemester($settings['semester'])->whereIn('target_grade', self::GRADES)
            ->orderBy('sort_order')->orderBy('id')->get()->groupBy('target_grade');
        $catalog = empty($settings['materials']) ? [] : $this->catalog();
        $result = [];
        $total = 0;
        $mappings = $settings['material_pos'] ?? [];
        foreach (self::GRADES as $grade) {
            $streams = [];
            foreach ($targets->get($grade, []) as $target) {
                $category = $target->category;
                $pos = $this->position($category);
                if (! $pos) {
                    $gaps[] = "$grade: kategori belum dipetakan ($category)";
                    continue;
                }
                $title = $target->title;
                $key = $this->key("$grade:target:$target->id");
                $parts = preg_split('/[;\r\n]+/u', $target->description ?? '');
                $parts = array_filter(array_map('trim', $parts), fn ($s) => $s !== '' && ! str_starts_with($s, 'Sumber:'));
                foreach (array_values($parts ?: [$title]) as $i => $unit) {
                    $streams[$pos][$category][] = compact('grade', 'category', 'title', 'unit', 'pos', 'key') + ['part' => $i + 1];
                }
            }
            foreach ($settings['materials'][$grade] ?? [] as $id) {
                $item = $catalog[$id] ?? null;
                if (! $item || $item['start_page'] > $item['end_page'] || $item['end_page'] - $item['start_page'] > 5000) {
                    throw ValidationException::withMessages(['materials' => 'Materi PPG atau rentang halaman tidak valid.']);
                }
                $pos = $settings['material_pos'][$id] ?? null;
                unset($mappings[$id]);
                $key = $pos ? $this->key("$grade:ppg:$id") : null;
                foreach ($item['end_page'] ? range($item['start_page'], $item['end_page']) : [null] as $page) {
                    // Legacy unclassified selections stay visible as references only.
                    $streams[$pos ?? 'other']['ppg'][] = compact('grade', 'pos', 'key') + [
                        'category' => 'ppg', 'title' => $item['title'], 'part' => $page ?? 1,
                        'unit' => $page ? "Halaman $page" : $item['title'],
                    ];
                }
            }
            foreach ($streams as $pos => $categories) {
                $units = [];
                if ($pos === 'other') {
                    $pages = $categories['ppg'] ?? [];
                    unset($categories['ppg']);
                    for ($i = 0; $categories; $i++) {
                        foreach ($categories as $category => $list) {
                            if (isset($list[$i])) {
                                $units[] = $list[$i];
                            } else {
                                unset($categories[$category]);
                            }
                        }
                    }
                    array_push($units, ...$pages);
                } else {
                    $units = array_merge(...array_values($categories));
                }
                $total += count($units);
                if ($total > 12000) {
                    throw ValidationException::withMessages(['materials' => 'Maksimum 12000 unit per semester.']);
                }
                $this->allocate($units, array_column($calendar, $pos), $pos, $result[substr($grade, 0, 3)]);
            }
        }
        if ($mappings) {
            throw ValidationException::withMessages(['material_pos' => 'Materi belum dipilih.']);
        }
        return $result;
    }

    private function key(string $source): string
    {
        return hash_hmac('sha256', 'kbm:'.$source, app('encrypter')->getKey());
    }

    private function allocate(array $units, array $weights, string $pos, ?array &$result): void
    {
        $sum = array_sum($weights);
        $n = count($units);
        $time = $cursor = 0;
        foreach ($weights as $i => $weight) {
            $start = $time;
            $time += $weight;
            // Cycle sparse other activities. Each pass extends that unit by its share of the assigned minutes.
            if ($pos === 'other' && $n < count($weights) && ! in_array(null, array_column($units, 'pos'), true)) {
                $j = $i % $n;
                if (! isset($totals[$j])) {
                    $totals[$j] = $elapsed[$j] = 0;
                    for ($k = $j; $k < count($weights); $k += $n) {
                        $totals[$j] += $weights[$k];
                    }
                }
                $result[$i][] = $units[$j] + ['portion' => [$elapsed[$j], $elapsed[$j] + $weight, $totals[$j]]];
                $elapsed[$j] += $weight;
            } elseif ($pos !== 'other') {
                // Exact integer intersections partition each core unit once.
                for ($j = intdiv($start * $n, $sum); $j * $sum < $time * $n; $j++) {
                    $result[$i][] = $units[$j] + ['portion' => [max(0, $start * $n - $j * $sum), min($sum, $time * $n - $j * $sum), $sum]];
                }
            } else {
                $end = intdiv(2 * $time * $n + $sum, 2 * $sum);
                while ($cursor < $end) {
                    $result[$i][] = $units[$cursor++] + ['portion' => [0, 1, 1]];
                }
            }
        }
    }

    public static function positions(array $minutes, array $targets, array $grades): array
    {
        $rows = [];
        foreach (self::DEFAULTS as $pos => $_) {
            if (!isset($minutes[$pos])) {
                continue;
            }
            $review = $grades;
            foreach ($targets as $target) {
                if (($target['pos'] ?? null) === $pos) {
                    $review = array_diff($review, [$target['grade']]);
                }
            }
            $rows[] = ['pos' => $pos, 'minutes' => (int) $minutes[$pos], 'review_grades' => array_values($review)];
        }
        return $rows;
    }
}
