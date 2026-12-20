<?php

namespace App\Services;

use App\Models\TeacherProfile;
use Illuminate\Validation\ValidationException;

final class KbmGroups
{
    private const STANDARD = '7+8+9,10+11+12';

    public static function grades(string $group): array
    {
        if (in_array($group, ['smp', 'sma'], true)) {
            return array_values(array_filter(KbmTargets::GRADES, fn ($g) => str_starts_with($g, $group.'_')));
        }
        if (!preg_match('/^k(?:[789]|1[012])(?:-(?:[789]|1[012]))*$/D', $group)) {
            return [];
        }
        return array_map(fn ($n) => KbmTargets::GRADES[$n - 7], explode('-', substr($group, 1)));
    }

    private static function partition(string $value): array
    {
        $parts = [];
        $seen = [];
        foreach (explode(',', $value) as $part) {
            $numbers = explode('+', $part);
            foreach ($numbers as $n) {
                if (!in_array($n, ['7','8','9','10','11','12'], true) || isset($seen[$n])) {
                    throw ValidationException::withMessages(['groups' => 'Setiap kelas 7–12 harus muncul tepat sekali.']);
                }
                $seen[$n] = true;
            }
            sort($numbers, SORT_NUMERIC);
            $parts[$numbers[0]] = 'k'.implode('-', $numbers);
        }
        if (count($seen) !== 6) {
            throw ValidationException::withMessages(['groups' => 'Kelas 7–12 belum lengkap.']);
        }
        ksort($parts);
        return array_values($parts);
    }

    public static function rules(array $settings, array $calendar): array
    {
        $rules = [];
        foreach ($settings['groups'] ?? [] as $scope => $text) {
            [$when, $pos] = array_pad(explode(':', $scope, 2), 2, null);
            if ((!isset($calendar[$when]) && $when !== 'default' && !isset(TeacherProfile::NIGHTS[$when]))
                || ($pos !== null && !isset(KbmTargets::DEFAULTS[$pos]))) {
                throw ValidationException::withMessages(['groups' => 'Hari, tanggal atau pos rombel tidak valid.']);
            }
            $rules[$scope] = self::partition($text);
        }
        $rules['default'] ??= self::partition(self::STANDARD);
        return $rules;
    }

    public static function blocks(array $rules, string $date, string $night, array $minutes): array
    {
        $blocks = [];
        foreach (KbmTargets::DEFAULTS as $pos => $_) {
            $groups = $rules["$date:$pos"] ?? $rules[$date] ?? $rules["$night:$pos"] ?? $rules[$night]
                ?? $rules["default:$pos"] ?? $rules['default'];
            $blocks[] = [$groups, [$pos => $minutes[$pos]]];
        }
        if ($blocks[0][0] === $blocks[1][0] && $blocks[0][0] === $blocks[2][0]) {
            $groups = array_map(fn ($g) => match ($g) {
                'k7-8-9' => 'smp', 'k10-11-12' => 'sma', default => $g,
            }, $blocks[0][0]);
            return [[$groups, $minutes]];
        }
        return $blocks;
    }

    public static function teacherKey(int $id): string
    {
        return hash_hmac('sha256', 'kbm:teacher:'.$id, app('encrypter')->getKey());
    }

    public static function piece(string $date, array $unit): string
    {
        ksort($unit);
        return hash('sha256', $date.json_encode($unit, JSON_THROW_ON_ERROR));
    }

    // Apply simultaneously against the original allocation. Never duplicate, split or silently lose a lock.
    public static function move(array $units, array $calendar, array $moves, array $immutable): array
    {
        if (!$moves) {
            return $units;
        }
        $dates = array_keys($calendar);
        $indices = array_flip($dates);
        $result = [];
        foreach ($units as $level => $days) {
            foreach ($days as $i => $items) {
                foreach ($items as $item) {
                    $key = self::piece($dates[$i], $item);
                    $to = $i;
                    if (isset($moves[$key])) {
                        $dest = $moves[$key];
                        if (!isset($item['key'], $indices[$dest]) || isset($immutable[$dates[$i]]) || isset($immutable[$dest])) {
                            throw ValidationException::withMessages(['moves' => 'Tanggal asal atau tujuan tidak dapat diubah.']);
                        }
                        $to = $indices[$dest];
                        $item['locked_from'] = $dates[$i];
                        unset($moves[$key]);
                    }
                    $result[$level][$to][] = $item;
                }
            }
        }
        if ($moves) {
            throw ValidationException::withMessages(['moves' => 'Porsi terkunci berubah. Periksa kembali draf.']);
        }
        return $result;
    }
}
