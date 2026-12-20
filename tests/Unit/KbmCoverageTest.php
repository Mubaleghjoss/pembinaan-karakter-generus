<?php

namespace Tests\Unit;

use App\Services\KbmCoverage;
use PHPUnit\Framework\TestCase;

final class KbmCoverageTest extends TestCase
{
    public function test_only_comparable_distinct_targets_are_checked_once(): void
    {
        $unit = fn ($key, $from, $to, $grade = 'smp_7', $context = 'Contoh', $category = 'tajwid') => [
            'key' => $key, 'grade' => $grade, 'pos' => 'other', 'category' => $category, 'title' => 'Uji',
            'reference' => compact('from', 'to', 'context') + ['source' => 'Uji', 'type' => 'bab'],
        ];
        $session = ['date' => '2027-01-04', 'minutes' => ['other' => 30], 'grades' => ['smp_7', 'sma_12'],
            'targets' => [
                $unit('a', 2, 10), $unit('a', 2, 10), $unit('b', 2, 10, context: ' CONTOH '),
                $unit('c', 3, 4), $unit('d', 11, 12), $unit('e', 15, 16),
                $unit('f', 2, 10, 'sma_12'), $unit('g', 2, 10, context: 'Lain'),
                $unit('h', 2, 10, category: 'hafalan'), ['pos' => null, 'key' => null],
            ]];
        $summary = KbmCoverage::summarize([$session], ['guru']);
        $this->assertFalse($summary['schedule_ready']);
        $pos = $summary['grades'][0]['positions'][2];
        $this->assertSame(7, $pos['targets']);
        $this->assertSame(['duplicate', 'overlap', 'gap'], array_column($pos['issues'], 'code'));
        $this->assertSame([2, 3, 13], array_column($pos['issues'], 'from'));
        $this->assertSame([10, 4, 14], array_column($pos['issues'], 'to'));
        $this->assertSame([], $summary['grades'][5]['positions'][2]['issues']);
        $this->assertSame(0, $summary['grades'][0]['positions'][0]['targets']);
    }
}
