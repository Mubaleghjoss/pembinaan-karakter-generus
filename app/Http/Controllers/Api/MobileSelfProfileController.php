<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Siswa;
use App\Models\User;
use App\Services\MobileAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

final class MobileSelfProfileController extends Controller
{
    // Label, maximum length, optional write rules. No rules means read-only.
    // Staff phone and email are both login identifiers on the web.
    private const STAFF = [
        'username' => ['Username', 120],
        'name' => ['Nama lengkap', 160, ['required']],
        'phone' => ['Nomor HP', 30],
        'email' => ['Email', 160],
    ];

    private const PHONE = ['nullable', 'regex:/\A\+?[0-9](?:[ -]?[0-9]){7,14}\z/'];

    // The two accounts share a row, not a profile. Birth date can determine target grade.
    private const GENERUS = [
        'nis' => ['NIS', 30],
        'nama' => ['Nama Generus', 100, ['required']],
        'phone' => ['Nomor HP Generus', 20, self::PHONE],
        'tempat_lahir' => ['Tempat lahir', 120, ['nullable']],
        'tanggal_lahir' => ['Tanggal lahir', 10],
    ];

    private const PARENT = [
        'ortu_username' => ['Username', 255],
        'nama_wali' => ['Nama orang tua atau wali', 100, ['required']],
        'phone_wali' => ['Nomor HP orang tua atau wali', 20, self::PHONE],
        'email_wali' => ['Email orang tua atau wali', 160, ['nullable', 'email']],
    ];

    public function show(Request $request): JsonResponse
    {
        $actor = $request->user();

        return $this->profile($actor, $this->schema($actor, $actor->currentAccessToken()));
    }

    public function update(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $owner = $request->user();
            $actor = $owner->newQuery()->lockForUpdate()->findOrFail($owner->getKey());
            $token = $owner->currentAccessToken();
            abort_unless($token instanceof PersonalAccessToken, 403);
            $token = $actor->tokens()->whereKey($token->getKey())->lockForUpdate()->first();
            $schema = $this->schema($actor, $token);
            $changes = $this->changes($request, $schema);

            if ($actor instanceof User && $actor->isGuru()) {
                $teacher = $actor->teacherProfile()->lockForUpdate()->first();
                abort_unless($teacher?->is_active, 403);
                $teacher->update(['name' => $changes['name']]);
            }
            $actor->update($changes);

            return $this->profile($actor, $schema);
        }, 3);
    }

    private function schema(object $actor, ?object $token): array
    {
        abort_unless($token instanceof PersonalAccessToken && $token->getKey(), 403);
        if ($actor instanceof Siswa) {
            abort_if(in_array('kbm:guru', $token->abilities ?? [], true), 403);

            return match (MobileAccount::roleOf($actor, $token)) {
                'siswa' => self::GENERUS,
                'ortu' => self::PARENT,
                default => abort(403),
            };
        }

        abort_unless($actor instanceof User && $actor->isActive() && ! $actor->isLocked()
            && ! $actor->must_change_password && $actor->role?->is_active, 403);
        // Guru uses a restricted token (legacy accounts may have a wildcard).
        abort_unless($token->abilities === ['*'] || ($actor->isGuru() && $token->abilities === ['kbm:guru']), 403);
        abort_if($actor->isGuru() && ! $actor->teacherProfile?->is_active, 403);

        return self::STAFF;
    }

    private function changes(Request $request, array $schema): array
    {
        $input = $request->json()->all();
        $rules = [];
        foreach ($schema as $key => $field) {
            if (isset($field[2])) {
                $rules[$key] = ['sometimes', 'bail', 'string', 'max:'.$field[1], 'not_regex:/\p{Cc}/u', ...$field[2]];
            }
        }
        if (! $request->isJson() || ! $input || $request->query->count() || array_diff_key($input, $rules)) {
            throw ValidationException::withMessages(['profile' => 'Kirim hanya kolom profil yang dapat diubah.']);
        }

        return Validator::make($input, $rules)->validate();
    }

    private function profile(User|Siswa $actor, array $schema): JsonResponse
    {
        $fields = [];
        foreach ($schema as $key => $field) {
            $value = $actor->getAttribute($key);
            $fields[] = [
                'key' => $key,
                'label' => $field[0],
                'value' => $key === 'tanggal_lahir' ? $value?->toDateString() : ($value === null ? null : (string) $value),
                'editable' => isset($field[2]),
                'max_length' => $field[1],
            ];
        }

        return response()->json(['data' => ['fields' => $fields]])->header('Cache-Control', 'private, no-store');
    }
}
