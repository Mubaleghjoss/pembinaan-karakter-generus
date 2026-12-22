<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SyncPublishedSessionsToKbm extends Command
{
    protected $signature = 'kbm:sync-published-sessions';
    protected $description = 'Sinkronkan sesi teacher_schedule_sessions yang sudah published ke kbm_lessons agar tampil di /guru/kbm';

    public function handle(): int
    {
        $periods = DB::table('teacher_schedule_periods')
            ->where('status', 'published')
            ->orderBy('month')
            ->get();

        if ($periods->isEmpty()) {
            $this->info('Tidak ada periode jadwal berstatus published.');
            return self::SUCCESS;
        }

        $createdTotal = 0;

        foreach ($periods as $period) {
            $sessions = DB::table('teacher_schedule_sessions as s')
                ->leftJoin('kbm_lessons as l', 'l.session_id', '=', 's.id')
                ->where('s.period_id', $period->id)
                ->where('s.status', 'scheduled')
                ->whereNull('l.id')
                ->select('s.id', 's.session_date', 's.rombel', 's.start_time', 's.end_time')
                ->get();

            if ($sessions->isEmpty()) {
                continue;
            }

            $term = 'sync-'.substr((string) $period->month, 0, 7);
            $plan = DB::table('kbm_plans')->where('published_term', $term)->first();

            if (!$plan) {
                $planId = (string) Str::uuid();
                DB::table('kbm_plans')->insert([
                    'id' => $planId,
                    'published_term' => $term,
                    'settings' => json_encode(['synced_from_period_id' => $period->id, 'month' => $period->month]),
                    'snapshot' => json_encode(['sessions_count' => $sessions->count()]),
                    'created_by' => $period->created_by ?? 1,
                    'published_by' => $period->published_by ?? 1,
                    'published_at' => $period->published_at ?? now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                $planId = $plan->id;
            }

            foreach ($sessions as $session) {
                DB::table('kbm_lessons')->insert([
                    'id' => (string) Str::uuid(),
                    'plan_id' => $planId,
                    'session_id' => $session->id,
                    'targets' => json_encode([]),
                    'minutes' => json_encode([]),
                ]);
                $createdTotal++;
            }

            $this->info("Periode {$period->month}: {$sessions->count()} sesi disinkronkan ke plan {$term}.");
        }

        $this->info("Selesai. Total {$createdTotal} sesi baru dibuat di kbm_lessons.");
        return self::SUCCESS;
    }
}
