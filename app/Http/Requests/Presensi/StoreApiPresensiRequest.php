<?php

namespace App\Http\Requests\Presensi;

use App\Models\User;

class StoreApiPresensiRequest extends StorePresensiRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->canCreateApiManualAttendance();
    }
}
