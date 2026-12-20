<?php

namespace App\Services;

use App\Models\KarakterLuhur;
use App\Models\PointTransaction;
use App\Models\QuranReadingEntry;
use App\Models\SiswaKarakterChecklist as Work;
use App\Support\TugasPkgKarakterLuhurLink as Link;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

/** Live context only. Never a grade, period balance or part of a rapor snapshot. */
final class KbmVerifiedContext
{
    public function summary(int $student, string $from, string $through): array
    {
        $result = ['quran_days'=>null, 'task_days'=>null, 'linked_characters'=>null, 'net_task_points'=>null];
        if ($through < $from) {
            return $result;
        }
        $until = CarbonImmutable::parse($through)->addDay()->toDateString();
        if (Schema::hasTable('quran_reading_entries')) {
            // Reading dates, not page totals or undated cumulative khatam progress.
            $result['quran_days'] = QuranReadingEntry::where('siswa_id', $student)
                ->where('status', QuranReadingEntry::STATUS_VERIFIED)->whereNotNull('verified_at')
                ->where('reading_date', '>=', $from)->where('reading_date', '<', $until)
                ->distinct()->count('reading_date');
        }
        if (! Schema::hasTable('siswa_karakter_checklist')) {
            return $result;
        }

        // Same verified winner as Pencapaian PKG, before joining either source.
        $daily = Work::where('siswa_id', $student)->whereNotNull('verified_at')
            ->where('checked_at', '>=', $from)->where('checked_at', '<', $until)
            ->selectRaw('MIN(id) AS winner')->groupBy('karakter_id')->groupByRaw('DATE(checked_at)');
        $work = Work::query()->joinSub($daily, 'daily', 'daily.winner', '=', 'siswa_karakter_checklist.id');
        $columns = 'COUNT(*) AS tasks';
        if (Schema::hasColumn('siswa_karakter_checklist', 'karakter_luhur_snapshot_id') && Schema::hasTable('karakter_luhurs')) {
            $catalog = KarakterLuhur::active()->whereBetween('nomor', [Link::FIRST_NUMBER, Link::LAST_NUMBER])->select('id','nomor');
            $work->leftJoinSub($catalog, 'catalog', 'catalog.id', '=', 'karakter_luhur_snapshot_id');
            $columns .= ', COUNT(DISTINCT catalog.nomor) AS characters';
        }
        $counts = $work->toBase()->selectRaw($columns)->first();
        $result['task_days'] = (int) $counts->tasks;
        $result['linked_characters'] = isset($counts->characters) ? (int) $counts->characters : null;

        // Signed postings include reversals. No balance, bonuses or guessed links.
        if ($counts->tasks && Schema::hasTable('point_transactions')) {
            $points = PointTransaction::where('siswa_id', $student)->where('source', 'character')
                ->where('reference_type', Work::class)->whereIn('reference_id', $daily)
                ->where('created_at', '>=', $from)->where('created_at', '<', $until)
                ->where(fn ($q) => $q->whereNull('metadata->event')->orWhere('metadata->event', '!=', 'period_reset'))
                ->selectRaw('SUM(points) AS net')->toBase()->first();
            $result['net_task_points'] = isset($points->net) ? (int) $points->net : null;
        }
        return $result;
    }
}
