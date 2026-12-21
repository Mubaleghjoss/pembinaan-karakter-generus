<?php

namespace App\Http\Requests\Presensi;

use App\Models\User;

class StoreApiPresensiRequest extends StorePresensiRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'attendance_schedule_id' => ['sometimes', 'required', 'integer', 'min:1'],
        ];
    }

    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->canCreateApiManualAttendance()
            && (! $this->has('attendance_schedule_id') || $user->isAdmin() || $user->isTeacher());
    }
}
