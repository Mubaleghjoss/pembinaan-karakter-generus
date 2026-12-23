<?php

namespace App\Http\Controllers\Api;

use App\Services\KbmTargets;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MobileActivityController extends KbmController
{
    private const AUDIENCES = ['siswa', 'ortu', 'pamong', 'guru', 'admin', 'pengurus'];

    private function responseData(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'role' => 'admin', 'data' => $data])
            ->header('Cache-Control', 'private, no-store');
    }

    private function record(object $row): array
    {
        return [
            'id' => $row->id, 'revision' => (int) $row->revision,
            'type' => $row->type, 'title' => $row->title, 'location' => $row->location,
            'date' => $row->date, 'start_time' => substr($row->start_time, 0, 5),
            'end_time' => substr($row->end_time, 0, 5), 'grade' => $row->grade,
            'audiences' => json_decode($row->audiences, true, flags: JSON_THROW_ON_ERROR),
            'cancelled' => $row->cancelled_at !== null,
        ];
    }

    public function index(Request $request): JsonResponse
    {
        abort_unless($this->role($request) === 'admin', 403);
        $month = $request->validate(['month' => 'sometimes|required|date_format:Y-m'])['month'] ?? now()->format('Y-m');
        $first = \Carbon\CarbonImmutable::parse($month.'-01');
        $rows = DB::table('kbm_activities')->whereBetween('date', [$first->toDateString(), $first->endOfMonth()->toDateString()])
            ->orderBy('date')->orderBy('start_time')->orderBy('id')->get();
        return $this->responseData(['month' => $month, 'records' => $rows->map(fn ($row) => $this->record($row))->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->saveActivity($request, null);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->saveActivity($request, $id);
    }

    private function saveActivity(Request $request, ?string $id): JsonResponse
    {
        abort_unless($this->role($request) === 'admin', 403);
        $control = $request->validate([
            'revision' => $id ? 'required|integer|min:1' : 'prohibited',
            'cancel' => $id ? 'sometimes|required|boolean' : 'prohibited',
        ]);
        $now = now();
        if ($id && $request->boolean('cancel')) {
            $changes = ['cancelled_at' => $now, 'active_key' => null];
        } else {
            $changes = $request->validate([
                'type' => 'required|string|in:pkg_monthly,extra_activity',
                'title' => 'required|string|max:120', 'location' => 'present|nullable|string|max:160',
                'date' => 'required|date_format:Y-m-d|after_or_equal:2000-01-01|before_or_equal:2100-12-31',
                'start_time' => 'required|date_format:H:i', 'end_time' => 'required|date_format:H:i|after:start_time',
                'grade' => ['present', 'nullable', 'string', Rule::in(KbmTargets::GRADES)],
                'audiences' => 'required|array|list|min:1|max:6',
                'audiences.*' => ['required', 'string', 'distinct', Rule::in(self::AUDIENCES)],
            ]);
            abort_if($changes['grade'] && array_diff($changes['audiences'], ['siswa', 'ortu', 'pamong']), 422,
                'Batas kelas hanya untuk Generus, Ortu, dan Pamong binaan.');
            sort($changes['audiences']);
            $changes['audiences'] = json_encode($changes['audiences'], JSON_THROW_ON_ERROR);
            $changes['active_key'] = hash('sha256', json_encode([
                $changes['type'], $changes['date'], $changes['start_time'], $changes['end_time'],
                $changes['grade'], $changes['audiences'], mb_strtolower($changes['title']),
            ], JSON_THROW_ON_ERROR));
        }

        try {
            return DB::transaction(function () use ($request, $changes, $id, $control, $now) {
                $changes['updated_at'] = $now;
                if ($id === null) {
                    $id = (string) Str::uuid();
                    DB::table('kbm_activities')->insert($changes + ['id' => $id, 'revision' => 1, 'created_at' => $now]);
                } else {
                    $changes['revision'] = (int) $control['revision'] + 1;
                    $updated = DB::table('kbm_activities')->where('id', $id)->whereNull('cancelled_at')
                        ->where('revision', $control['revision'])->update($changes);
                    abort_unless($updated, DB::table('kbm_activities')->where('id', $id)->exists() ? 409 : 404,
                        'Kegiatan berubah atau dibatalkan. Muat ulang.');
                }
                $record = $this->record(DB::table('kbm_activities')->find($id));
                DB::table('kbm_activity_revisions')->insert([
                    'activity_id' => $id, 'revision' => $record['revision'], 'actor_id' => $request->user()->id,
                    'snapshot' => json_encode($record, JSON_THROW_ON_ERROR), 'created_at' => $now,
                ]);
                return $this->responseData($record);
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Kegiatan sudah ada. Muat ulang.');
        }
    }
}
