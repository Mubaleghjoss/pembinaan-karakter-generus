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

    public function distribute(array $settings, int $count, array &$gaps): array
    {
        $targets = MateriTarget::active()->forSemester($settings['semester'])->whereIn('target_grade', self::GRADES)
            ->orderBy('sort_order')->orderBy('id')->get()->groupBy('target_grade');
        $catalog = empty($settings['materials']) ? [] : $this->catalog();
        $result = [];
        $total = 0;
        foreach (self::GRADES as $grade) {
            $units = [];
            foreach ($targets->get($grade, []) as $target) {
                $parts = preg_split('/[;\r\n]+/u', $target->description ?? '');
                $parts = array_filter(array_map('trim', $parts), fn ($s) => $s !== '');
                foreach ($parts ?: [$target->title] as $unit) {
                    $units[] = ['grade' => $grade, 'category' => $target->category, 'title' => $target->title, 'unit' => $unit];
                }
            }
            foreach ($settings['materials'][$grade] ?? [] as $key) {
                $item = $catalog[$key] ?? null;
                if (! $item || $item['start_page'] > $item['end_page'] || $item['end_page'] - $item['start_page'] > 5000) {
                    throw ValidationException::withMessages(['materials' => 'Materi PPG atau rentang halaman tidak valid.']);
                }
                foreach ($item['end_page'] ? range($item['start_page'], $item['end_page']) : [null] as $page) {
                    $units[] = ['grade' => $grade, 'category' => 'ppg', 'title' => $item['title'], 'unit' => $page ? "Halaman $page" : $item['title']];
                }
                if ($total + count($units) > 12000) {
                    throw ValidationException::withMessages(['materials' => 'Maksimum 12000 unit per semester.']);
                }
            }
            $total += count($units);
            if (! $units) {
                $gaps[] = "$grade: target";
                continue;
            }
            // Cumulative rounded boundaries avoid front-loading sparse or leftover units.
            $begin = 0;
            for ($i = 0; $i < $count; $i++) {
                $end = intdiv(2 * ($i + 1) * count($units) + $count, 2 * $count);
                foreach (array_slice($units, $begin, $end - $begin) as $unit) {
                    $result[substr($grade, 0, 3)][$i][] = $unit;
                }
                $begin = $end;
            }
        }
        return $result;
    }
}
