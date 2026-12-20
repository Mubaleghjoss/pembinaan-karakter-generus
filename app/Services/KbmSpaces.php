<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

final class KbmSpaces
{
    public static function inventory(array $rooms, int $limit): array
    {
        $result = [];
        foreach ($rooms as $room) {
            $name = trim(preg_replace('/\s+/u', ' ', $room['name']));
            $key = mb_strtolower($name);
            if ($name === '' || isset($result[$key])) {
                throw ValidationException::withMessages(['rooms'=>'Nama ruang harus unik dan tidak kosong.']);
            }
            $result[$key] = ['name'=>$name,'capacity'=>min($limit ?: 1000, (int)$room['capacity'])];
        }
        uasort($result, fn ($a,$b) => $a['capacity'] <=> $b['capacity']);
        return $result;
    }

    // Blocks never overlap. Reserve explicit rooms first; largest groups get first fit.
    public static function assign(array $groups, string $prefix, array $counts, array $rooms, array &$locks, array &$gaps): array
    {
        $assigned = $sizes = [];
        foreach ($groups as $group) {
            $slot = $prefix.$group;
            if (isset($locks[$slot])) {
                $key = mb_strtolower($locks[$slot]);
                if (!isset($rooms[$key])) {
                    throw ValidationException::withMessages(['room'=>'Ruang tidak tersedia atau sudah dipakai pada waktu ini.']);
                }
                $assigned[$group] = $rooms[$key];
                unset($rooms[$key], $locks[$slot]);
            }
            $sizes[$group] = array_sum(array_intersect_key($counts,array_flip(KbmGroups::grades($group))));
        }
        arsort($sizes);
        foreach ($sizes as $group=>$size) {
            if (!isset($assigned[$group])) {
                foreach ($rooms as $key=>$room) {
                    if ($room['capacity'] >= $size) {
                        $assigned[$group] = $room;
                        unset($rooms[$key]);
                        break;
                    }
                }
            }
            if (!isset($assigned[$group]) || $assigned[$group]['capacity'] < $size) {
                $gaps[] = $prefix.$group.": perlu ruang untuk $size siswa";
            }
        }
        return $assigned;
    }
}
