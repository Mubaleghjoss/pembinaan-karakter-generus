<?php

namespace App\Services;

use App\Models\TeacherScheduleSession;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class PublicAgenda
{
    public function __construct(private EventPolicy $policy) {}

    // Always include today for the scanner, even while browsing a different month.
    public function snapshot(?string $month = null): array
    {
        $now = CarbonImmutable::now(DeskAttendance::ZONE);
        $first = $now->startOfMonth();
        $min = $first->subMonths(12)->format('Y-m');
        $max = $first->addMonths(12)->format('Y-m');
        if ($month !== null) {
            abort_unless($month >= $min && $month <= $max, 422);
            $first = CarbonImmutable::parse($month.'-01', DeskAttendance::ZONE);
        }
        $from = ($month === null ? $now : $first)->toDateString();
        $last = $month === null ? $now->addDays(30)->toDateString() : $first->endOfMonth()->toDateString();
        $today = $now->toDateString();
        $events = [];
        $keys = DB::table('desk_attendance_rules')->where('enabled', true)->where('is_public', true)
            ->pluck('source_key')->flip();
        if ($keys->isNotEmpty()) {
            $sessions = TeacherScheduleSession::where('status', 'scheduled')
                ->where(fn ($q) => $q->inSessionDays($from, $last)
                    ->orWhere(fn ($q) => $q->inSessionDays($today, $today)))
                ->pluck('id')->mapWithKeys(fn ($id) => ['kbm:'.$id=>'kbm']);
            $activities = DB::table('kbm_activities')->whereNull('cancelled_at')
                ->whereIn('type', ['pkg_monthly','extra_activity'])
                ->where(fn ($q) => $q->whereBetween('date', [$from, $last])->orWhere('date', $today))
                ->pluck('type', 'id')->mapWithKeys(fn ($type, $id) => ['activity:'.$id=>$type]);
            foreach ($sessions->union($activities)->intersectByKeys($keys) as $key=>$type) {
                [$source, $id] = explode(':', $key, 2);
                try {
                    $event = DB::transaction(fn () => $this->policy->resolve($source, $id));
                } catch (NotFoundHttpException|ModelNotFoundException) {
                    continue;
                }
                if (!$event['public'] || !$event['enabled'] || ($event['date'] !== $today
                    && ($event['date'] < $from || $event['date'] > $last))) {
                    continue;
                }
                // Never serialize the policy result: it includes rosters and officer grants.
                $events[] = [
                    'event_source'=>$event['source'], 'event_id'=>$event['id'], 'event_version'=>$event['version'],
                    'type'=>$type, 'title'=>$event['title'], 'date'=>$event['date'],
                    'start'=>$event['start']->getTimestampMs(), 'end'=>$event['end']->getTimestampMs(),
                    'open'=>$event['open']->getTimestampMs(), 'cutoff'=>$event['cutoff']->getTimestampMs(),
                    'close'=>$event['close']->getTimestampMs(),
                    'methods'=>array_values(array_intersect(['qr','face'], $event['methods'])),
                ];
            }
        }
        usort($events, fn ($a, $b) => [$a['start'],$a['event_id']] <=> [$b['start'],$b['event_id']]);
        return ['server_ms'=>CarbonImmutable::now(DeskAttendance::ZONE)->getTimestampMs(),
            'month'=>$first->format('Y-m'), 'min'=>$min, 'max'=>$max, 'events'=>$events];
    }
}
