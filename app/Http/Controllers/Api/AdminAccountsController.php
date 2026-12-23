<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Siswa;
use App\Models\User;
use App\Services\AccountResetAudit;
use App\Services\TeacherAccountReset;
use App\Support\StudentLoginHistory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminAccountsController extends Controller
{
    public function __construct(private readonly AccountResetAudit $audit) {}

    private function canRename(string $role): bool
    {
        return $role === 'pamong' || (in_array($role, ['siswa', 'ortu'], true) && StudentLoginHistory::ready());
    }
    private const LOGIN = ['pamong' => 'username', 'guru' => 'username', 'siswa' => 'nis', 'ortu' => 'ortu_username'];
    private const NAME = ['pamong' => 'name', 'guru' => 'name', 'siswa' => 'nama', 'ortu' => 'nama_wali'];

    private function authorizeAdmin(Request $request): void
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->isActive() && $actor->isAdmin(), 403);
    }

    public function capabilities(Request $request)
    {
        $this->authorizeAdmin($request);
        $guarded = StudentLoginHistory::ready();
        return response()->json(['data' => [
            'accounts' => array_map(fn ($rename) => ['can_rename' => $rename, 'can_reset_password' => true,
                'reservation_version' => $guarded ? 1 : null], ['pamong' => true, 'guru' => false, 'siswa' => $guarded, 'ortu' => $guarded]),
            'materi' => ['can_manage' => true, 'max_pdf_bytes' => 10485760, 'folders_endpoint' => '/api/v1/materi/folders'],
        ]])->header('Cache-Control', 'private, no-store');
    }

    private function accounts(string $role): Builder
    {
        return match ($role) {
            'pamong' => User::query()->whereHas('role', fn ($q) => $q->where('name', User::ROLE_TEACHER)),
            'guru' => User::query()->whereHas('role', fn ($q) => $q->where('name', User::ROLE_GURU)),
            'siswa' => Siswa::query(),
            'ortu' => Siswa::query()->whereNotNull('ortu_username')->where('ortu_username', '<>', ''),
        };
    }

    private function summary(User|Siswa $account, string $role, bool $rename): array
    {
        $login = $account->{self::LOGIN[$role]};
        return ['id' => $account->id, 'username' => $login, 'can_rename' => $rename,
            'name' => $account->{self::NAME[$role]} ?: ($role === 'ortu' ? $account->nama : $login)];
    }

    public function index(Request $request, string $role)
    {
        $this->authorizeAdmin($request);
        $student = in_array($role, ['siswa', 'ortu'], true);
        $filters = $request->validate([
            'search' => 'nullable|string|max:120', 'page' => 'sometimes|integer|min:1|max:1000000',
            'status' => 'nullable|in:inactive,locked,never',
            'kelas' => $student ? 'nullable|string|max:120' : 'prohibited',
        ]);
        $name = self::NAME[$role];
        $login = self::LOGIN[$role];
        $query = $this->accounts($role);
        $timestamp = $role === 'ortu' ? 'ortu_last_login_at' : 'last_login_at';
        $tracked = Schema::hasColumn($query->getModel()->getTable(), $timestamp);
        $columns = ['id', $name, $login, 'status', $student ? 'is_active' : 'locked_until'];
        if ($role === 'ortu') $columns[] = 'nama';
        if ($tracked) $columns[] = $timestamp;

        if ($student && isset($filters['kelas'])) {
            $kelas = $filters['kelas'];
            if (ctype_digit($kelas)) {
                $query->where('kelas_id', $kelas);
            } else {
                $query->whereHas('kelas', fn ($q) => $q->where('nama', 'like', '%'.$kelas.'%'));
            }
        }
        switch ($filters['status'] ?? null) {
            case 'inactive':
                if ($student) {
                    $query->where(fn ($q) => $q->where('is_active', false)->orWhereNotIn('status', ['active', 'graduated']));
                } else {
                    $query->where('status', '<>', 'active');
                }
                break;
            case 'locked':
                $student ? $query->whereRaw('1 = 0') : $query->where('locked_until', '>', now());
                break;
            case 'never':
                // No recorded timestamp, not proof that the account has never been used.
                $tracked ? $query->whereNull($timestamp) : $query->whereRaw('1 = 0');
                break;
        }
        if (($filters['search'] ?? '') !== '') {
            $term = '%'.$filters['search'].'%';
            $query->where(function ($q) use ($name, $login, $term, $role) {
                $q->where($name, 'like', $term)->orWhere($login, 'like', $term);
                if ($role === 'ortu') $q->orWhere('nama', 'like', $term);
            });
        }
        $page = $query->orderBy($name)->orderBy('id')->paginate(15, $columns);
        $rename = $this->canRename($role);
        $history = $this->audit->histories($role, $page->getCollection()->modelKeys());
        return response()->json([
            'data' => $page->getCollection()->map(function ($row) use ($role, $rename, $tracked, $timestamp, $history) {
                $active = $row instanceof Siswa ? $row->canLogin() : $row->isActive();
                $locked = $row instanceof User && $row->isLocked();
                return $this->summary($row, $role, $rename) + [
                    'status_label' => $locked ? ($active ? 'Terkunci' : 'Nonaktif, terkunci') : ($active ? 'Aktif' : 'Nonaktif'),
                    'last_login_at' => $tracked ? $row->$timestamp?->toISOString() : null,
                    'login_tracked' => $tracked,
                    'reset_history' => $history[$row->id] ?? [],
                ];
            }),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
                'login_scope' => $tracked ? ($student ? 'web' : 'login_or_activity') : null,
                'reset_history_available' => $history !== null],
        ])->header('Cache-Control', 'private, no-store');
    }

    private function conflict(): ValidationException
    {
        return ValidationException::withMessages(['username' => 'Nama pengguna tidak tersedia atau ambigu.']);
    }

    private function ensureUnique(User|Siswa $account, string $role, string $login): void
    {
        $others = $account->newModelQuery()->whereKeyNot($account->getKey());
        $others->where(function ($q) use ($role, $login) {
            $q->where(self::LOGIN[$role], $login);
            if (in_array($role, ['pamong', 'guru'], true)) {
                $q->orWhere('email', $login);
                if (preg_match('/\A\d{10,15}\z/', $login)) $q->orWhere('phone', $login);
            }
        });
        if (trim($login) === '' || $others->exists()) throw $this->conflict();
    }

    public function rename(Request $request, string $role, string $id)
    {
        $this->authorizeAdmin($request);
        abort_unless($this->canRename($role), 409, 'Perubahan identitas belum aman.');
        $rules = ['required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]{2,119}\z/'];
        $expected = null;
        if ($role === 'pamong') {
            $rules[] = 'not_regex:/\A\d{10,15}\z/';
        } else {
            $body = $request->isJson() ? json_decode($request->getContent(), true) : null;
            $expected = $body['current_username'] ?? null;
            if (($body['confirm'] ?? null) !== true || !is_string($expected) || !is_string($body['username'] ?? null)
                || $request->input('username') !== $body['username']) {
                throw ValidationException::withMessages(['confirm' => 'Konfirmasikan identitas lama dan baru.']);
            }
            $rules[] = $role === 'siswa' ? 'max:20' : 'max:50';
        }
        $login = $request->validate(['username' => $rules])['username'];
        try {
            $account = DB::transaction(function () use ($role, $id, $login, $expected) {
                $account = $this->accounts($role)->lockForUpdate()->findOrFail($id);
                $field = self::LOGIN[$role];
                if ($account instanceof Siswa) {
                    abort_unless($expected === $account->$field && StudentLoginHistory::reserved($field, $expected) === $account->id,
                        409, 'Identitas berubah. Muat ulang daftar akun.');
                    if (StudentLoginHistory::reserved($field, $login) !== null) throw $this->conflict();
                    // Never silently change a missing password's NIS-based fallback.
                    abort_if($role === 'siswa' && (!$account->password || !$account->ortu_password), 409,
                        'Atur kata sandi siswa dan orang tua terlebih dahulu.');
                }
                $this->ensureUnique($account, $role, $login);
                $account->$field = $login;
                $account->saveOrFail();
                if ($account instanceof Siswa) {
                    abort_unless(StudentLoginHistory::reserved($field, $login) === $account->id, 409);
                }
                return $account;
            }, 3);
        } catch (QueryException $e) {
            if ($e instanceof UniqueConstraintViolationException || str_contains($e->getMessage(), 'reserved student login')) throw $this->conflict();
            throw $e;
        }
        return response()->json(['data' => $this->summary($account, $role, true)])->header('Cache-Control', 'private, no-store');
    }

    public function resetVerified(Request $request, string $role, string $id)
    {
        return $this->resetPassword($request, $role, $id);
    }

    public function resetPassword(Request $request, string $role, string $id)
    {
        // Strip credentials from flashable input; read only raw JSON to preserve whitespace.
        $queryPassword = $request->query->has('admin_password');
        $request->query->remove('admin_password');
        $request->request->remove('admin_password');
        if ($request->isJson()) $request->json()->remove('admin_password');
        $this->authorizeAdmin($request);
        $actor = $request->user();
        $body = $request->isJson() ? json_decode($request->getContent(), true) : null;
        $password = $body['admin_password'] ?? null;
        if ($queryPassword || ! is_string($password) || $password === ''
            || strlen($password) > 4096 || ! Hash::check($password, $actor->getAuthPassword())) {
            throw ValidationException::withMessages(['admin_password' => 'Kata sandi admin tidak valid.']);
        }
        unset($password, $body['admin_password']);
        if (!is_array($body) || ($body['confirm'] ?? null) !== true) {
            throw ValidationException::withMessages(['confirm' => 'Konfirmasi harus berupa boolean true pada JSON.']);
        }
        $expected = $body['current_username'] ?? null;
        if ($request->query->has('current_username') || (($role === 'guru' || array_key_exists('current_username', $body))
            && (! is_string($expected) || trim($expected) === ''))) {
            throw ValidationException::withMessages(['current_username' => 'Konfirmasikan nama pengguna dalam JSON.']);
        }
        $temporary = $role === 'guru' ? null : bin2hex(random_bytes(24));
        $generated = $this->applyPassword($actor, $role, $id, $expected,
            $temporary === null ? null : Hash::make($temporary), verified: true);

        return $this->temporaryPasswordResponse($temporary ?? $generated);
    }

    public function setPassword(Request $request, string $role, string $id)
    {
        // Never use normalized input for credentials or the exact identity comparison.
        $hasQuery = $request->query->count() !== 0;
        foreach (['new_password', 'admin_password', 'new_password_confirmation'] as $key) {
            $request->query->remove($key);
            $request->request->remove($key);
            if ($request->isJson()) $request->json()->remove($key);
        }
        $this->authorizeAdmin($request);
        $body = $request->isJson() ? json_decode($request->getContent(), true) : null;
        $expected = $body['current_username'] ?? null;
        $password = $body['new_password'] ?? null;
        $invalidBody = $hasQuery || !is_array($body) || array_diff(array_keys($body), ['current_username', 'new_password']);
        unset($body);
        if (!is_string($expected) || Str::trim($expected) === '') {
            throw ValidationException::withMessages(['current_username' => 'Kirim nama pengguna saat ini dalam JSON.']);
        }
        if ($invalidBody || !is_string($password) || strlen($password) > 72 || mb_strlen($password) < 8
            || str_contains($password, "\0") || Str::trim($password) === ''
            || Str::lower(Str::trim($password)) === Str::lower(Str::trim($expected))) {
            throw ValidationException::withMessages(['new_password' => 'Gunakan 8 karakter hingga 72 byte, berbeda dari nama pengguna.']);
        }
        $hash = Hash::make($password);
        unset($password);
        $this->applyPassword($request->user(), $role, $id, $expected, $hash, verified: false);

        return response()->json(['data' => ['updated' => true]])->header('Cache-Control', 'private, no-store');
    }

    private function lockSessionAdmin(User $actor): User
    {
        $current = User::query()->lockForUpdate()->find($actor->getKey());
        abort_unless($current && $current->isActive(), 403);
        $current->setRelation('role', $current->role()->lockForUpdate()->first());
        abort_unless($current->isAdmin(), 403);
        // A persisted Sanctum token may have been revoked since authentication.
        $tokenId = $actor->currentAccessToken()->id ?? null;
        if ($tokenId !== null) {
            $token = $current->tokens()->whereKey($tokenId)->lockForUpdate()->first();
            abort_unless($token && !$token->expires_at?->isPast(), 401);
        }
        return $current;
    }

    /** A null hash requests the legacy Guru-generated temporary credential. */
    private function applyPassword(User $actor, string $role, string $id, ?string $expected, ?string $hash, bool $verified): ?string
    {
        return DB::transaction(function () use ($role, $id, $hash, $actor, $expected, $verified) {
            if (!$verified) $actor = $this->lockSessionAdmin($actor);
            $account = $this->accounts($role)->lockForUpdate()->findOrFail($id);
            if ($role === 'guru') {
                $account->setRelation('role', $account->role()->lockForUpdate()->first());
                abort_unless($account->isGuru(), 404);
            }
            $login = (string) $account->{self::LOGIN[$role]};
            abort_if($expected !== null && $expected !== $login, 409, 'Identitas berubah. Muat ulang daftar akun.');
            $this->ensureUnique($account, $role, $login);
            if ($role === 'guru') {
                $this->audit->record($actor, $role, $account->getKey(), $verified);
                $reset = app(TeacherAccountReset::class);
                if ($hash === null) return $reset->reset($account);
                $reset->applyHash($account, $hash);
                return null;
            }
            $column = $role === 'ortu' ? 'ortu_password' : 'password';
            $plain = $account instanceof User ? 'plain_password' : $column.'_plain';
            $account->newModelQuery()->whereKey($account->getKey())->update([$column => $hash, $plain => null]);
            $this->audit->record($actor, $role, $account->getKey(), $verified);
            if ($account instanceof User) {
                $account->tokens()->delete();
                return;
            }
            // Student and parent share a token owner. Match only explicit single-role tokens.
            $account->tokens()->select(['id', 'abilities'])->chunkById(100, function ($tokens) use ($account, $role) {
                $ids = $tokens->filter(function ($token) use ($role) {
                    $abilities = (array) $token->abilities;
                    return in_array($role, $abilities, true) && !in_array('*', $abilities, true)
                        && !in_array($role === 'ortu' ? 'siswa' : 'ortu', $abilities, true);
                })->modelKeys();
                if ($ids) $account->tokens()->whereIn('id', $ids)->delete();
            });
        }, 3);
    }

    private function temporaryPasswordResponse(string $temporary)
    {
        return response()->json(['data' => ['temporary_password' => $temporary]])->header('Cache-Control', 'private, no-store');
    }
}
