<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Local daily markers only. A marker never authorizes or generates a feed item. */
final class KbmReminderDigest
{
    private function key(string $day): string
    {
        return 'kbm:due:'.$day;
    }

    public function tick(): void
    {
        if (config('kbm.scheduled_reminders') !== true) {
            return;
        }
        $now = now('Asia/Jakarta');
        $day = $now->toDateString();
        $markers = [];
        foreach (DB::table('kbm_followups')->whereNull('completed_at')->where('due', '<=', $day)->select('id')->cursor() as $task) {
            $markers[hash('sha256', $task->id)] = true;
        }
        Cache::store('file')->put($this->key($day), $markers, $now->copy()->endOfDay());
    }

    public function markers(string $day): array
    {
        return config('kbm.scheduled_reminders') === true ? Cache::store('file')->get($this->key($day), []) : [];
    }
}
