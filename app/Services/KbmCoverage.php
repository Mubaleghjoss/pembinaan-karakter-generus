<?php

namespace App\Services;

/** Diagnostic only: never mutate the snapshot compared at publication. */
final class KbmCoverage
{
    public static function summarize(array $sessions, array $gaps): array
    {
        $days = $slots = $targets = $parts = $assigned = [];
        foreach ($sessions as $session) {
            $date = $session['date'];
            $days[$date] = true;
            foreach ($session['grades'] as $grade) {
                foreach ($session['minutes'] ?? [] as $pos => $minutes) {
                    $slots[$grade][$pos][$date] = $minutes;
                }
            }
            foreach ($session['targets'] as $unit) {
                if (!isset($unit['key'], $unit['pos'])) {
                    continue; // PPG tanpa nilai
                }
                $grade = $unit['grade'];
                $pos = $unit['pos'];
                $key = $unit['key'];
                $targets[$grade][$pos][$key] ??= $unit;
                $parts[$grade][$pos][$key.':'.($unit['part'] ?? 1)] = true;
                $assigned[$grade][$pos][$date] = true;
            }
        }

        $grades = [];
        $review = false;
        foreach (KbmTargets::GRADES as $grade) {
            $positions = [];
            foreach (KbmTargets::DEFAULTS as $pos => $_) {
                $dates = $slots[$grade][$pos] ?? [];
                $items = $targets[$grade][$pos] ?? [];
                $issues = self::issues($items);
                $partCount = count($parts[$grade][$pos] ?? []);
                $overLimit = $partCount > count($dates);
                $review = $review || !$dates || !$items || $issues || $overLimit;
                $positions[] = [
                    'pos' => $pos, 'meetings' => count($dates), 'minutes' => array_sum($dates),
                    'assigned_meetings' => count($assigned[$grade][$pos] ?? []),
                    'targets' => count($items), 'parts' => $partCount, 'requires_sharing' => $overLimit,
                    'issues' => $issues,
                ];
            }
            $grades[] = compact('grade', 'positions');
        }

        return ['meeting_days' => count($days), 'schedule_ready' => $days && !$gaps,
            'needs_review' => $review, 'grades' => $grades];
    }

    private static function issues(array $items): array
    {
        $issues = $streams = [];
        foreach ($items as $key => $unit) {
            if (!trim($unit['title'] ?? '') || !trim($unit['category'] ?? '')) {
                $issues[] = ['code' => 'missing_metadata', 'target' => $key];
                continue;
            }
            $ref = $unit['reference'] ?? [];
            $source = self::normalize($ref['source'] ?? '');
            $context = self::normalize($ref['context'] ?? '');
            if (!$source || !$context || empty($ref['type']) || ($ref['from'] ?? 0) < 1 || ($ref['to'] ?? 0) < $ref['from']) {
                $issues[] = ['code' => 'missing_reference', 'target' => $key];
                continue;
            }
            $stream = json_encode([$unit['category'], $ref['type'], $source, $context], JSON_THROW_ON_ERROR);
            $streams[$stream][] = [$ref['from'], $ref['to'], $key];
        }
        foreach ($streams as $ranges) {
            sort($ranges);
            $seen = [];
            $end = 0;
            $previous = null;
            foreach ($ranges as [$from, $to, $target]) {
                $id = "$from:$to";
                if (isset($seen[$id])) {
                    $issues[] = compact('target', 'from', 'to') + ['code' => 'duplicate', 'related' => $seen[$id]];
                    continue;
                }
                $seen[$id] = $target;
                // Compare with the furthest endpoint, not the last (possibly nested) range.
                if ($previous && $from <= $end) {
                    $issues[] = ['code' => 'overlap', 'target' => $target, 'related' => $previous,
                        'from' => $from, 'to' => min($end, $to)];
                } elseif ($previous && $from > $end + 1) {
                    $issues[] = ['code' => 'gap', 'target' => $target, 'related' => $previous,
                        'from' => $end + 1, 'to' => $from - 1];
                }
                if ($to > $end) {
                    $end = $to;
                    $previous = $target;
                }
            }
        }
        foreach ($issues as &$issue) {
            $issue['title'] = $items[$issue['target']]['title'] ?? '';
        }
        return $issues;
    }

    private static function normalize(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text)));
    }
}
