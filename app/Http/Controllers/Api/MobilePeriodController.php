<?php

namespace App\Http\Controllers\Api;

use App\Models\TeacherProfile;
use App\Services\KbmPlanner;
use App\Services\KbmTargets;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MobilePeriodController extends KbmController
{
    protected function ownPlans(Request $request): Builder
    {
        abort_unless($this->role($request) === 'admin', 403);
        return DB::table('kbm_plans')->where('created_by', $this->actor($request)->id)
            ->whereNotNull('settings->period->from');
    }

    public function index(Request $request)
    {
        $query = $this->ownPlans($request);
        $input = $request->validate(['id' => 'sometimes|required|uuid', 'page' => 'sometimes|integer|between:1,100000']);
        if (isset($input['id'])) {
            $plan = $query->where('id', $input['id'])->first();
            abort_unless($plan, 404);
            $result = $this->detail($request, $plan);
            if ($result['data']['publishable'] && !app(KbmPlanner::class)->readySnapshot($plan)) {
                $result['data']['stale'] = true;
                $result['data']['publishable'] = false;
                $result['data']['coverage']['schedule_ready'] = false;
            }
        } else {
            $page = (int) ($input['page'] ?? 1);
            $plans = $query->orderByDesc('created_at')->orderByDesc('id')
                ->simplePaginate(20, ['id', 'created_at', 'published_at', 'settings'], 'page', $page);
            $result = ['data' => [
                'weekdays' => array_keys(TeacherProfile::NIGHTS), 'page' => $page, 'more' => $plans->hasMorePages(),
                'records' => $plans->getCollection()->map(function ($plan) {
                    $settings = json_decode($plan->settings, true, flags: JSON_THROW_ON_ERROR);
                    return ['id' => $plan->id, 'period' => $settings['period'], 'copy_from' => $settings['copy_from'] ?? null,
                        'created_at' => $plan->created_at, 'published_at' => $plan->published_at,
                        'status' => $plan->published_at ? 'published' : 'draft'];
                }),
            ]];
        }
        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    private function detail(Request $request, object $plan): array
    {
        // Use the same redacted, keyed projection as the semester preview, never raw model IDs.
        $data = parent::preview($request, $plan->id)['data'];
        $data['created_at'] = $plan->created_at;
        $data['published_at'] = $plan->published_at;
        $data['supports_clear_teacher'] = false;
        $data['stale'] = false;
        // The legacy preview checks only 2027 months and a single start time.
        $fixed = \App\Models\TeacherSchedulePeriod::whereBetween('month', [
            substr($data['period']['from'], 0, 7).'-01', $data['period']['to'],
        ])->get(['month'])->keyBy(fn ($p) => $p->month->format('Y-m'));
        $now = now('Asia/Jakarta')->format('Y-m-d H:i');
        foreach ($data['sessions'] as &$row) {
            $night = strtolower(CarbonImmutable::parse($row['date'])->englishDayOfWeek);
            $row['editable'] = !$plan->published_at && !$fixed->has(substr($row['date'], 0, 7))
                && $row['date'].' '.($data['times'][$night] ?? $data['start_time']) > $now;
        }
        unset($row);
        return ['data' => $data];
    }

    public function generate(Request $request, KbmPlanner $planner): array
    {
        $query = $this->ownPlans($request);
        $time = ['required', 'date_format:H:i', 'regex:/^(?:(?:1[89]|2[01]):[0-5]\d|22:[0-2]\d)$/D'];
        $nights = implode(',', array_keys(TeacherProfile::NIGHTS));
        $rules = [
            'month' => 'sometimes|required|date_format:Y-m|starts_with:2026-12,2027-|prohibits:from,to',
            'from' => 'required_without:month|date_format:Y-m-d|starts_with:2026-12-,2027-',
            'to' => 'required_without:month|date_format:Y-m-d|after_or_equal:from|starts_with:2026-12-,2027-',
            'copy_from' => 'sometimes|required|uuid',
            'weekdays' => 'sometimes|required|array|list|max:3', 'weekdays.*' => 'required|string|distinct|in:'.$nights,
            'start_time' => ['sometimes', ...$time], 'times' => 'sometimes|array:'.$nights, 'times.*' => $time,
            'mode' => 'sometimes|required|string|in:automatic,manual',
            'excluded_dates' => 'sometimes|array|list|max:184', 'excluded_dates.*' => 'required|date_format:Y-m-d|distinct',
            'minutes' => 'sometimes|array:quran,hadits,other|size:3', 'minutes.*' => 'required|integer|between:1,88',
            'groups' => 'sometimes|array|max:400', 'groups.*' => 'required|string|max:32',
            'capacity' => 'nullable|integer|between:1,1000',
            'rooms' => 'sometimes|array|list|max:60', 'rooms.*' => 'array:name,capacity',
            'rooms.*.name' => 'required|string|max:60', 'rooms.*.capacity' => 'required|integer|between:1,1000',
            'pins' => 'sometimes|array|max:1500', 'pins.*' => 'required|string|regex:/^[a-f0-9]{64}$/D',
            'room_locks' => 'sometimes|array|max:1500', 'room_locks.*' => 'required|string|max:60',
        ];
        if (array_diff(array_keys($request->all()), array_filter(array_keys($rules), fn ($key) => !str_contains($key, '.')))) {
            throw ValidationException::withMessages(['period' => 'Kolom tidak diizinkan.']);
        }
        $settings = $request->validate($rules);
        if (isset($settings['month'])) {
            $first = CarbonImmutable::parse($settings['month'].'-01', 'Asia/Jakarta');
            $from = $first->toDateString();
            $to = $first->endOfMonth()->toDateString();
        } else {
            $from = $settings['from'];
            $to = $settings['to'];
        }
        $semester = (int) substr($from, 5, 2) > 6 ? 1 : 2;
        if (substr($from, 0, 4) !== substr($to, 0, 4) || ($semester === 2 && $to > '2027-06-30')) {
            throw ValidationException::withMessages(['to' => 'Pilih satu semester saja.']);
        }
        unset($settings['month'], $settings['from'], $settings['to']);
        $settings['period'] = compact('from', 'to');
        $settings['semester'] = $semester;
        if (isset($settings['copy_from'])) {
            $source = (clone $query)->where('id', $settings['copy_from'])->first();
            abort_unless($source, 404);
            $base = json_decode($source->settings, true, flags: JSON_THROW_ON_ERROR);
            // A different range must never inherit date-specific locks, holidays or publication metadata.
            $fields = ['start_time', 'weekdays', 'times', 'minutes', 'rooms', 'capacity', 'mode', 'groups'];
            if ($base['period']['from'] === $from && $base['period']['to'] === $to) {
                array_push($fields, 'excluded_dates', 'pins', 'room_locks');
            } else {
                $base['groups'] = array_filter($base['groups'] ?? [], fn ($key) => !preg_match('/^\d{4}-/', $key), ARRAY_FILTER_USE_KEY);
            }
            $settings += array_intersect_key($base, array_flip($fields));
        }
        $settings += ['weekdays' => array_keys(TeacherProfile::NIGHTS), 'start_time' => '19:30',
            'minutes' => KbmTargets::DEFAULTS, 'mode' => 'automatic'];
        foreach ($settings['rooms'] ?? [] as $i => $room) {
            $settings['rooms'][$i]['name'] = trim(preg_replace('/\s+/u', ' ', $room['name']));
        }
        $snapshot = $planner->build($settings);
        $id = (string) Str::orderedUuid();
        DB::table('kbm_plans')->insert([
            'id' => $id, 'settings' => json_encode($settings, JSON_THROW_ON_ERROR),
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_by' => $this->actor($request)->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return $this->detail($request, $query->where('id', $id)->firstOrFail());
    }

    public function publish(Request $request, string $id, KbmPlanner $planner): array
    {
        abort_unless(Str::isUuid($id) && $this->ownPlans($request)->where('id', $id)->exists(), 404);
        return parent::publish($request, $id, $planner);
    }
}
