<?php

namespace App\Http\Controllers\Api;

use App\Models\TeacherProfile;
use App\Models\TeacherScheduleAssignment;
use App\Models\TeacherScheduleRequest;
use App\Services\AcademicSubstitution;
use App\Services\KbmGroups;
use App\Services\KbmPlanner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MobileDutyController extends KbmController
{
    public function __construct(private readonly AcademicSubstitution $substitution) {}

    private function result(array $data): JsonResponse
    {
        return response()->json(compact('data'))->header('Cache-Control', 'private, no-store');
    }

    private function fields(Request $request, array $rules): array
    {
        if (array_diff(array_keys($request->all()), array_keys($rules))) {
            throw ValidationException::withMessages(['data' => 'Kolom tidak diizinkan.']);
        }
        return $request->validate($rules);
    }

    private function lockedSlot(int $id, ?int $profile = null): TeacherScheduleAssignment
    {
        $slot = TeacherScheduleAssignment::whereKey($id)
            ->when($profile, fn ($q) => $q->where('teacher_profile_id', $profile))
            ->lockForUpdate()->firstOrFail();
        $session = $slot->session()->where('status', 'scheduled')->lockForUpdate()->firstOrFail();
        $session->period()->where('status', 'published')->lockForUpdate()->firstOrFail();
        abort_unless(KbmGroups::grades($session->rombel) && (in_array($session->rombel, ['smp', 'sma'], true)
            || DB::table('kbm_lessons')->where('session_id', $session->id)->exists()), 404);
        abort_if($this->substitution->hasActivity($session->id, true)
            || $session->session_date->toDateString().' '.KbmPlanner::clock($session->start_time) <= now('Asia/Jakarta')->toDateTimeString(),
            409, 'Sesi sudah dimulai atau sudah ada kegiatan.');
        return $slot->setRelation('session', $session);
    }

    public function respond(Request $request, int $id): JsonResponse
    {
        abort_unless($this->role($request) === 'guru', 403);
        $actor = $this->actor($request);
        $input = $this->fields($request, [
            'available' => 'required|boolean', 'reason' => 'required_if:available,false|nullable|string|max:500',
            'expected_date' => 'required|string|date_format:Y-m-d', 'expected_start_time' => 'required|string|date_format:H:i',
        ]);
        if (!is_bool($input['available'])) {
            throw ValidationException::withMessages(['available' => 'Gunakan true atau false.']);
        }
        $reason = $input['available'] ? null : trim($input['reason'] ?? '');
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Alasan wajib diisi.']);
        }
        return DB::transaction(function () use ($actor, $id, $input, $reason) {
            $profile = TeacherProfile::whereKey($actor->teacherProfile->id)->where('user_id', $actor->id)
                ->where('is_active', true)->lockForUpdate()->first();
            // A stale or deactivated profile fails authorization before any slot lookup.
            abort_unless($profile, 403);
            $slot = $this->lockedSlot($id, $profile->id);
            abort_unless($slot->session->session_date->toDateString() === $input['expected_date']
                && substr(KbmPlanner::clock($slot->session->start_time), 0, 5) === $input['expected_start_time'],
                409, 'Jadwal berubah. Muat ulang sesi.');
            $status = $input['available'] ? 'confirmed' : 'declined';
            if ($slot->confirmation_status === $status && $slot->confirmation_note === $reason) {
                return $this->result(['assignment_id' => $id, 'confirmation_status' => $status]);
            }
            abort_unless(in_array($slot->confirmation_status, ['pending', 'confirmed'], true), 409, 'Penugasan berubah.');
            if (!$input['available']) {
                $slot->requests()->updateOrCreate([
                    'teacher_profile_id' => $profile->id, 'request_type' => TeacherScheduleRequest::TYPE_UNABLE,
                    'status' => TeacherScheduleRequest::STATUS_PENDING,
                ], ['reason' => $reason]);
            }
            $slot->update(['confirmation_status' => $status, 'confirmation_note' => $reason, 'confirmed_at' => now()]);
            return $this->result(['assignment_id' => $id, 'confirmation_status' => $status]);
        }, 3);
    }

    // Legacy confirmations can be declined without a request. Materialize one only on POST.
    private function requestFor(TeacherScheduleAssignment $slot, bool $lock): ?TeacherScheduleRequest
    {
        $item = $slot->requests()->where('teacher_profile_id', $slot->teacher_profile_id)
            ->where('request_type', TeacherScheduleRequest::TYPE_UNABLE)->latest('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if ($item && $item->status !== TeacherScheduleRequest::STATUS_PENDING) {
            return null;
        }
        $item ??= $slot->requests()->make([
            'teacher_profile_id' => $slot->teacher_profile_id, 'request_type' => TeacherScheduleRequest::TYPE_UNABLE,
            'status' => TeacherScheduleRequest::STATUS_PENDING, 'reason' => $slot->confirmation_note ?: 'Berhalangan',
        ]);
        return $item->setRelation('assignment', $slot)->setRelation('teacher', $slot->teacher);
    }

    public function index(Request $request): JsonResponse
    {
        abort_unless($this->role($request) === 'admin', 403);
        $month = $this->fields($request, ['month' => 'sometimes|date_format:Y-m|starts_with:2026-12,2027-'])['month'] ?? null;
        $now = now('Asia/Jakarta');
        $slots = TeacherScheduleAssignment::where('confirmation_status', 'declined')
            ->whereHas('session', fn ($q) => $q->where('status', 'scheduled')
                ->whereHas('period', fn ($p) => $p->where('status', 'published'))
                ->where('session_date', '>=', $now->toDateString())
                ->when($month, fn ($s) => $s->whereYear('session_date', substr($month, 0, 4))->whereMonth('session_date', substr($month, 5))))
            ->with(['session.period', 'teacher'])->get();
        $data = [];
        foreach ($slots as $slot) {
            $session = $slot->session;
            $date = $session->session_date->toDateString();
            if ($date.' '.KbmPlanner::clock($session->start_time) <= $now->toDateTimeString()
                || !KbmGroups::grades($session->rombel) || (!in_array($session->rombel, ['smp', 'sma'], true)
                    && !DB::table('kbm_lessons')->where('session_id', $session->id)->exists())) {
                continue;
            }
            $item = $this->requestFor($slot, false);
            if (!$item) {
                continue;
            }
            $choices = $this->substitution->recommend($item, mobile: true);
            $data[] = [
                'assignment_id' => (int) $slot->id, 'date' => $date, 'rombel' => $session->rombel, 'role' => $slot->role,
                'start_time' => substr($session->start_time, 0, 5), 'end_time' => substr($session->end_time, 0, 5),
                'name' => $slot->teacher->publicDisplayName(), 'reason' => $item->reason,
                'choices' => $choices->map(fn ($choice, $id) => [
                    'teacher' => KbmGroups::teacherKey($id), 'name' => $choice['name'],
                    'load' => $choice['load'], 'limit' => $choice['limit'],
                ])->values()->all(),
            ];
        }
        return $this->result(collect($data)->sortBy([['date', 'asc'], ['start_time', 'asc']])->values()->all());
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($this->role($request) === 'admin', 403);
        $input = $this->fields($request, [
            'assignment_id' => 'required|integer|min:1', 'teacher' => 'required|string|regex:/^[a-f0-9]{64}$/D',
        ]);
        return DB::transaction(function () use ($input, $request) {
            $slot = $this->lockedSlot($input['assignment_id']);
            abort_unless($slot->confirmation_status === 'declined', 409, 'Penugasan berubah.');
            $item = $this->requestFor($slot, true);
            abort_unless($item, 409, 'Permohonan sudah diproses.');
            $candidate = TeacherProfile::eligible()->pluck('id')->first(fn ($id) => KbmGroups::teacherKey($id) === $input['teacher']);
            abort_unless($candidate, 409, 'Guru tidak tersedia.');
            if (!$item->exists) {
                $item->save();
            }
            $this->substitution->apply($item, $candidate, $this->actor($request)->id, '', mobile: true);
            return $this->result(['assignment_id' => (int) $slot->id, 'confirmation_status' => 'pending']);
        }, 3);
    }
}
