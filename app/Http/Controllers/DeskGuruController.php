<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTeacherAvailabilityRequest;
use App\Models\Role;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Support\ParticipantProfileOptions;
use App\Support\WhatsappLink;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

final class DeskGuruController extends Controller
{
    private function admin(Request $request, bool $lock = false): void
    {
        $admin = $request->user('web');
        if ($lock) {
            $admin = User::lockForUpdate()->findOrFail($admin->id);
            $admin->setRelation('role', $admin->role()->lockForUpdate()->first());
        }
        abort_unless($admin?->isAdmin() && $admin->role?->is_active && $admin->isActive() && !$admin->isLocked(), 403);
    }

    public function create(Request $request)
    {
        $this->admin($request);
        return view('desk.guru-create', ['groups' => ParticipantProfileOptions::groups()]);
    }

    public function store(Request $request)
    {
        $this->admin($request);
        abort_if($request->query->count(), 422);
        $rules = (new StoreTeacherAvailabilityRequest())->rules();
        $data = $request->validate([
            'name' => $rules['name'], 'kelompok' => $rules['kelompok'], 'whatsapp' => $rules['whatsapp'],
            'username' => ['required', 'string', 'regex:/^[a-zA-Z][a-zA-Z0-9._-]{2,44}$/D'],
            'password' => ['bail', 'required', 'string', Password::defaults(), function ($field, $value, $fail) {
                if (strlen($value) > 72 || str_contains($value, "\0")) {
                    $fail('Password maksimal 72 bita dan tidak boleh mengandung karakter NUL.');
                }
            }],
        ]);
        $phone = WhatsappLink::normalizeOrFail($data['whatsapp']);
        $name = preg_replace('/\s+/', ' ', trim($data['name']));
        $username = $data['username'];
        $hash = Hash::make($data['password']);
        try {
            DB::transaction(function () use ($request, $phone, $name, $username, $hash, $data) {
                $this->admin($request, true);
                $role = Role::where('name', User::ROLE_GURU)->where('is_active', true)->lockForUpdate()->first();
                abort_unless($role?->name === User::ROLE_GURU, 409, 'Peran Guru tidak aktif.');
                $logins = [strtolower($username), $phone, '+'.$phone, '0'.substr($phone, 2), substr($phone, 2)];
                $duplicate = User::whereIn(DB::raw('lower(trim(username))'), $logins)
                    ->orWhereIn(DB::raw('lower(trim(email))'), $logins)
                    ->orWhereIn(DB::raw('lower(trim(phone))'), $logins)->lockForUpdate()->first(['id']);
                if ($duplicate || TeacherProfile::where('whatsapp_normalized', $phone)->lockForUpdate()->first(['id'])) {
                    $this->conflict();
                }
                // Older staff records can contain formatted local numbers.
                foreach (User::whereNotNull('phone')->select('phone')->cursor() as $existing) {
                    if (WhatsappLink::normalize($existing->phone) === $phone) {
                        $this->conflict();
                    }
                }
                $identity = ['name' => $name, 'kelompok' => $data['kelompok']];
                $user = User::create($identity + [
                    'username' => $username, 'password' => $hash, 'phone' => $phone,
                    'role_id' => $role->id, 'status' => 'active', 'theme_preference' => 'system',
                    'must_change_password' => true, 'password_changed_at' => null,
                ]);
                abort_unless($user->exists, 500);
                $profile = TeacherProfile::create($identity + [
                    'user_id' => $user->id, 'public_name' => Str::limit(explode(' ', $name)[0], 80, ''),
                    'whatsapp' => $data['whatsapp'], 'whatsapp_normalized' => $phone,
                    'participation_role' => TeacherProfile::ROLE_UNAVAILABLE, 'is_active' => false,
                    'rombels' => [], 'available_nights' => [], 'night_priorities' => [], 'competencies' => [],
                    'consent_version' => 'pending', 'consented_at' => null, 'submitted_at' => null,
                ]);
                abort_unless($profile->exists, 500);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            $this->conflict();
        } catch (QueryException) {
            abort(503, 'Akun Guru tidak dapat dibuat.');
        }
        return redirect()->route('desk.guru.create')->with('success', "Akun $username dibuat. Guru wajib mengganti password dan melengkapi kesediaan di web.");
    }

    private function conflict(): never
    {
        throw ValidationException::withMessages(['username' => 'Username atau WhatsApp sudah digunakan. Periksa akun dan profil yang ada.']);
    }
}
