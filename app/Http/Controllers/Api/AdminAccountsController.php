<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Siswa;
use App\Models\User;
use App\Services\TeacherAccountReset;
use App\Support\StudentLoginHistory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AdminAccountsController extends Controller
{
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
        $filters = $request->validate(['search' => 'nullable|string|max:120', 'page' => 'sometimes|integer|min:1|max:1000000']);
        $name = self::NAME[$role];
        $login = self::LOGIN[$role];
        $query = $this->accounts($role);
        if (($filters['search'] ?? '') !== '') {
            $term = '%'.$filters['search'].'%';
            $query->where(function ($q) use ($name, $login, $term, $role) {
                $q->where($name, 'like', $term)->orWhere($login, 'like', $term);
                if ($role === 'ortu') $q->orWhere('nama', 'like', $term);
            });
        }
        $page = $query->orderBy($name)->orderBy('id')->paginate(15, $role === 'ortu' ? ['id', $name, $login, 'nama'] : ['id', $name, $login]);
        $rename = $this->canRename($role);
        return response()->json([
            'data' => $page->getCollection()->map(fn ($row) => $this->summary($row, $role, $rename)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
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

    public function resetPassword(Request $request, string $role, string $id)
    {
        $this->authorizeAdmin($request);
        $body = $request->isJson() ? json_decode($request->getContent(), true) : null;
        if (!is_array($body) || ($body['confirm'] ?? null) !== true) {
            throw ValidationException::withMessages(['confirm' => 'Konfirmasi harus berupa boolean true pada JSON.']);
        }
        if ($role === 'guru') {
            $expected = $body['current_username'] ?? null;
            if (! is_string($expected) || trim($expected) === '') {
                throw ValidationException::withMessages(['current_username' => 'Konfirmasikan nama pengguna Guru.']);
            }
            $temporary = DB::transaction(function () use ($id, $expected) {
                $account = $this->accounts('guru')->lockForUpdate()->findOrFail($id);
                $account->setRelation('role', $account->role()->lockForUpdate()->first());
                abort_unless($account->isGuru(), 404);
                abort_unless($account->username === $expected, 409, 'Identitas berubah. Muat ulang daftar akun.');
                $this->ensureUnique($account, 'guru', $expected);

                return app(TeacherAccountReset::class)->reset($account);
            }, 3);

            return $this->temporaryPasswordResponse($temporary);
        }
        $temporary = bin2hex(random_bytes(24));
        $hash = Hash::make($temporary);
        DB::transaction(function () use ($role, $id, $hash) {
            $account = $this->accounts($role)->lockForUpdate()->findOrFail($id);
            $this->ensureUnique($account, $role, (string) $account->{self::LOGIN[$role]});
            $column = $role === 'ortu' ? 'ortu_password' : 'password';
            $account->newModelQuery()->whereKey($account->getKey())->update([$column => $hash]);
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
        return $this->temporaryPasswordResponse($temporary);
    }

    private function temporaryPasswordResponse(string $temporary)
    {
        return response()->json(['data' => ['temporary_password' => $temporary]])->header('Cache-Control', 'private, no-store');
    }
}
