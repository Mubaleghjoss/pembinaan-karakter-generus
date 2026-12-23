<?php

namespace App\Http\Controllers\Api;

use App\Models\TeacherProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MobileAvailabilityController extends KbmController
{
    private const OPTIONS = [
        'participation_role' => TeacherProfile::PARTICIPATION_ROLES,
        'rombels' => TeacherProfile::ROMBELS,
        'available_nights' => TeacherProfile::NIGHTS,
        'competencies' => TeacherProfile::COMPETENCIES,
        'material_readiness' => ['ready' => 'Siap', 'needs_support' => 'Perlu pendampingan'],
        'backup_contact_preference' => [
            'ready' => 'Bersedia', 'one_day_notice' => 'Minimal sehari sebelumnya',
            'unavailable' => 'Belum bersedia',
        ],
    ];

    private const LIST_FIELDS = ['rombels', 'available_nights', 'competencies'];

    private function profile(Request $request, bool $lock = false): TeacherProfile
    {
        abort_unless($this->role($request) === 'guru', 403);
        $actor = $this->actor($request);
        $query = TeacherProfile::whereKey($actor->teacherProfile->id)
            ->where('user_id', $actor->id)->where('is_active', true);
        if ($lock) {
            $query->lockForUpdate();
        }
        $profile = $query->first();
        abort_unless($profile, 403);
        return $profile;
    }

    private function result(TeacherProfile $profile): JsonResponse
    {
        $data = $profile->only(array_keys(self::OPTIONS));
        foreach (self::LIST_FIELDS as $field) {
            $data[$field] = array_values(array_unique($data[$field] ?? []));
        }
        $ranks = array_intersect_key($profile->night_priorities ?? [], array_flip($data['available_nights']));
        $data['night_priorities'] = (object) array_map('intval', $ranks);
        $data['monthly_limit'] = $profile->monthly_limit;
        $data['constraints'] = $profile->constraints;

        return response()->json(['role' => 'guru', 'data' => $data, 'options' => self::OPTIONS])
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request): JsonResponse
    {
        return $this->result($this->profile($request));
    }

    public function update(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $profile = $this->profile($request, true);
            $rules = [
                'monthly_limit' => ['sometimes', 'nullable', 'integer', 'between:1,3'],
                'constraints' => ['sometimes', 'nullable', 'string', 'max:1000'],
                'night_priorities' => ['sometimes', 'array:'.implode(',', array_keys(TeacherProfile::NIGHTS))],
            ];
            foreach (self::OPTIONS as $field => $options) {
                $choice = Rule::in(array_keys($options));
                if (in_array($field, self::LIST_FIELDS, true)) {
                    $rules[$field] = ['sometimes', 'array', 'list', 'max:'.count($options)];
                    $rules[$field.'.*'] = ['required', 'string', 'distinct', $choice];
                } else {
                    $rules[$field] = ['sometimes', 'required', 'string', $choice];
                }
            }
            $fields = [...array_keys(self::OPTIONS), 'monthly_limit', 'constraints', 'night_priorities'];
            if (! $request->all() || array_diff(array_keys($request->all()), $fields)) {
                throw ValidationException::withMessages(['data' => 'Kolom tidak diizinkan.']);
            }
            $rules['night_priorities.*'] = ['required', 'integer', 'between:1,3', 'distinct'];
            $data = $request->validate($rules);
            if (isset($data['available_nights']) || isset($data['night_priorities'])) {
                $nights = $data['available_nights'] ?? $profile->available_nights ?? [];
                $ranks = $data['night_priorities'] ?? $profile->night_priorities ?? [];
                if (isset($data['night_priorities']) && array_diff(array_keys($ranks), $nights)) {
                    throw ValidationException::withMessages(['night_priorities' => 'Pilih malam sebelum menentukan prioritas.']);
                }
                $data['night_priorities'] = collect($nights)
                    ->sortBy(fn ($night) => $ranks[$night] ?? 99)->values()
                    ->mapWithKeys(fn ($night, $index) => [$night => $index + 1])->all();
            }
            if (isset($data['constraints'])) {
                $text = trim($data['constraints']);
                $data['constraints'] = $text === '' ? null : $text;
            }
            $profile->update($data);
            return $this->result($profile);
        }, 3);
    }
}
