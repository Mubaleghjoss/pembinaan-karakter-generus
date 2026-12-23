<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTeacherAvailabilityRequest;
use App\Models\Role;
use App\Models\TeacherAvailabilityInvite;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Services\TeacherStatementDocumentService;
use App\Support\WhatsappLink;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class MobileTeacherAccountsController extends Controller
{
    private function admin(Request $request, bool $lock = false): void
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->isActive() && $actor->isAdmin(), 403);
        $token = $actor->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken && $token->exists && $request->bearerToken(), 403);
        if ($lock) {
            $actor = User::query()->lockForUpdate()->find($actor->id);
            abort_unless($actor && $actor->isActive(), 403);
            $actor->setRelation('role', $actor->role()->lockForUpdate()->first());
            abort_unless($actor->isAdmin(), 403);
            $token = $actor->tokens()->whereKey($token->id)->lockForUpdate()->first();
        }
        abort_unless($token && ! $token->expires_at?->isPast(), 401);
        abort_unless(in_array('*', $token->abilities ?? [], true), 403);
    }

    public function index(Request $request): JsonResponse
    {
        $this->admin($request);
        $filters = $request->validate([
            'search' => 'nullable|string|max:120', 'page' => 'sometimes|integer|min:1|max:1000000',
            'status' => 'sometimes|in:all,linked,unlinked,linkable',
        ]);
        $status = $filters['status'] ?? 'all';
        $users = $status === 'linkable';
        if ($users) {
            $query = User::query()->select('id', 'username', 'name')->where('status', 'active')
                ->whereHas('role', fn ($q) => $q->where('name', User::ROLE_GURU)->where('is_active', true))
                ->whereDoesntHave('teacherProfile');
        } else {
            $query = TeacherProfile::query()->select('id', 'name', 'kelompok', 'whatsapp_normalized', 'is_active', 'user_id')
                ->with(['user:id,name,username,role_id', 'user.role:id,name']);
            if ($status === 'linked') $query->whereNotNull('user_id');
            if ($status === 'unlinked') $query->whereNull('user_id');
        }
        if (($filters['search'] ?? '') !== '') {
            $term = '%'.$filters['search'].'%';
            $query->where(function ($q) use ($term, $users) {
                $q->where('name', 'like', $term);
                if ($users) {
                    $q->orWhere('username', 'like', $term);
                } else {
                    $q->orWhere('public_name', 'like', $term)->orWhere('kelompok', 'like', $term)
                        ->orWhere('whatsapp', 'like', $term)->orWhere('whatsapp_normalized', 'like', $term)
                        ->orWhereHas('user', fn ($u) => $u->where('username', 'like', $term)
                            ->whereHas('role', fn ($r) => $r->where('name', User::ROLE_GURU)));
                }
            });
        }
        $page = $query->orderBy('name')->orderBy('id')->paginate(15);
        return response()->json([
            'data' => $page->getCollection()->map(fn ($row) => $users ? $this->guru($row) : $this->profile($row)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ])->header('Cache-Control', 'private, no-store');
    }

    private function guru(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'username' => $user->username];
    }

    private function profile(TeacherProfile $profile): array
    {
        return [
            'id' => $profile->id, 'name' => $profile->name, 'kelompok' => $profile->kelompok,
            'whatsapp' => $profile->whatsapp_normalized, 'is_active' => $profile->is_active,
            'linked' => $profile->user_id !== null,
            'guru' => $profile->user?->isGuru() ? $this->guru($profile->user) : null,
        ];
    }

    public function store(Request $request, TeacherStatementDocumentService $documents): JsonResponse
    {
        $this->admin($request);
        abort_unless($request->isJson() && ! $request->query->count(), 422, 'Gunakan JSON tanpa parameter URL.');
        $body = $request->json()->all();
        foreach (['signature', 'access_code'] as $field) {
            $request->json()->remove($field);
        }
        $action = Validator::make($body, ['action' => 'required|string|in:create,link,register'])->validate()['action'];
        $rules = ['action' => 'required', 'teacher_profile_id' => 'required|integer|min:1'];
        if ($action === 'link') {
            $rules += ['user_id' => 'required|integer|min:1', 'current_username' => 'required|string|max:120'];
        } elseif ($action === 'register') {
            // Keep the public form's consent, signature and availability requirements. Night order is the priority.
            $form = StoreTeacherAvailabilityRequest::create('/', 'POST', $body);
            $rules = $form->rules() + ['action' => 'required', 'access_code' => 'required|string|min:6|max:32'];
            unset($rules['night_priorities'], $rules['night_priorities.*']);
            foreach (['available_nights', 'rombels', 'competencies'] as $key) {
                $rules[$key][] = 'list';
                $rules[$key.'.*'][] = 'string';
                $rules[$key.'.*'][] = 'distinct';
            }
        }
        if (array_diff(array_keys($body), array_filter(array_keys($rules), fn ($key) => ! str_contains($key, '.')))) {
            throw ValidationException::withMessages(['action' => 'Kolom tidak sesuai tindakan.']);
        }
        $data = Validator::make($body, $rules)->validate();
        $signature = null;
        $committed = false;
        try {
            if ($action === 'register') {
                $data['whatsapp_normalized'] = WhatsappLink::normalizeOrFail($data['whatsapp']);
                $data['invite_hash'] = hash('sha256', Str::upper(preg_replace('/\s+/', '', $data['access_code'])));
                $signature = $documents->storeSignature($data['signature']);
                unset($data['signature'], $data['access_code']);
            }
            $result = DB::transaction(function () use ($request, $data, $action, $signature) {
                $this->admin($request, true);
                $profile = $action === 'register' ? $this->register($data, $signature)
                    : TeacherProfile::query()->lockForUpdate()->findOrFail($data['teacher_profile_id']);
                abort_if($profile->user_id !== null, 409, 'Profil sudah tertaut.');
                $role = Role::query()->where('name', User::ROLE_GURU)->where('is_active', true)->lockForUpdate()->first();
                abort_unless($role && $role->name === User::ROLE_GURU, 409, 'Peran Guru tidak aktif.');
                $password = null;
                if ($action === 'link') {
                    $user = User::query()->where('role_id', $role->id)->where('status', 'active')
                        ->lockForUpdate()->findOrFail($data['user_id']);
                    abort_if($user->username !== $data['current_username'] || $user->teacherProfile()->lockForUpdate()->first(),
                        409, 'Identitas berubah atau akun sudah tertaut.');
                    $this->checkIdentity($user->username, $user->id);
                    if (filled($user->phone)) $this->checkIdentity($user->phone, $user->id);
                    if (filled($user->email)) $this->checkIdentity($user->email, $user->id);
                } else {
                    [$user, $password] = $this->createGuru($profile, $role);
                }
                $profile->user_id = $user->id;
                abort_unless($profile->save(), 500);
                $profile->setRelation('user', $user->setRelation('role', $role));
                $result = ['profile' => $this->profile($profile)];
                if ($password !== null) $result['initial_password'] = $password;
                return $result;
            }, 3);
            $committed = true;
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Profil atau identitas sudah digunakan.');
        } catch (QueryException) {
            // Do not propagate SQL bindings (password hashes, document paths) into logs or error responses.
            abort(503, 'Akun Guru tidak dapat diproses.');
        } finally {
            if (! $committed && $signature !== null) $documents->deleteSignature($signature);
        }
        return response()->json(['data' => $result], $action === 'link' ? 200 : 201)
            ->header('Cache-Control', 'private, no-store');
    }

    private function register(array $data, string $signature): TeacherProfile
    {
        $invite = TeacherAvailabilityInvite::query()->where('token_hash', $data['invite_hash'])->lockForUpdate()->first();
        if (! $invite?->isAvailable()) {
            throw ValidationException::withMessages(['access_code' => 'Kode akses tidak tersedia.']);
        }
        abort_if(TeacherProfile::query()->where('whatsapp_normalized', $data['whatsapp_normalized'])->lockForUpdate()->first(),
            409, 'Nomor WhatsApp sudah dipakai profil lain.');
        $name = preg_replace('/\s+/', ' ', trim($data['name']));
        $available = $data['participation_role'] !== TeacherProfile::ROLE_UNAVAILABLE;
        $nights = $available ? $data['available_nights'] : [];
        $priorities = [];
        foreach ($nights as $i => $night) $priorities[$night] = $i + 1;
        $profile = TeacherProfile::create([
            'invite_id' => $invite->id, 'name' => $name, 'public_name' => Str::limit(explode(' ', $name)[0], 80, ''),
            'kelompok' => $data['kelompok'], 'whatsapp' => $data['whatsapp'], 'whatsapp_normalized' => $data['whatsapp_normalized'],
            'participation_role' => $data['participation_role'], 'rombels' => $available ? $data['rombels'] : [],
            'available_nights' => $nights, 'night_priorities' => $priorities,
            'monthly_limit' => ! $available || $data['monthly_limit'] === '4_plus' ? null : (int) $data['monthly_limit'],
            'competencies' => $available ? $data['competencies'] : [], 'constraints' => $data['constraints'] ?? null,
            'material_readiness' => $available ? $data['material_readiness'] : null,
            'backup_contact_preference' => $available ? $data['backup_contact_preference'] : null,
            'signature_path' => $signature, 'consent_version' => 'v1', 'consented_at' => now(), 'submitted_at' => now(),
            'is_active' => true,
        ]);
        abort_unless($profile->exists && $invite->increment('used_count'), 500);
        return $profile;
    }

    private function checkIdentity(string $login, ?int $except = null): void
    {
        $query = User::query()->when($except !== null, fn ($q) => $q->whereKeyNot($except))
            ->where(fn ($q) => $q->where('username', $login)->orWhere('email', $login)->orWhere('phone', $login));
        abort_if(trim($login) === '' || $query->lockForUpdate()->first(['id']), 409, 'Identitas akun sudah digunakan.');
    }

    private function createGuru(TeacherProfile $profile, Role $role): array
    {
        $phone = WhatsappLink::normalizeOrFail($profile->whatsapp);
        abort_unless($phone === $profile->whatsapp_normalized, 409, 'Periksa nomor profil.');
        $this->checkIdentity($phone);
        $base = Str::limit('guru.'.(Str::slug($profile->name, '.') ?: 'pengajar'), 45, '');
        $username = $base;
        for ($i = 2; User::query()->where('username', $username)->orWhere('email', $username)->lockForUpdate()->first(['id']); $i++) {
            $username = Str::limit($base, 44 - strlen((string) $i), '').'.'.$i;
        }
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $password = '';
        for ($i = 0; $i < 12; $i++) $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        $user = User::create([
            'name' => $profile->name, 'username' => $username, 'phone' => $phone, 'kelompok' => $profile->kelompok,
            'password' => Hash::make($password), 'role_id' => $role->id, 'status' => 'active',
            'must_change_password' => true, 'password_changed_at' => null, 'theme_preference' => 'system',
        ]);
        abort_unless($user->exists, 500);
        return [$user, $password];
    }
}
