<?php

namespace App\Services;

use App\Models\Kelas;
use App\Models\KelompokBinaan;
use App\Models\TeacherProfile;
use App\Models\Siswa;
use App\Models\User;
use App\Support\StudentLoginHistory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class DeskPeople
{
    public const TYPES = ['generus'=>'Generus', 'guru'=>'Guru', 'pamong'=>'Pamong', 'ortu'=>'Orang tua', 'admin'=>'Admin'];
    public const LOGIN = ['generus'=>'nis', 'ortu'=>'ortu_username', 'guru'=>'username', 'pamong'=>'username', 'admin'=>'username'];
    public const NAME = ['generus'=>'nama', 'ortu'=>'nama_wali', 'guru'=>'name', 'pamong'=>'name', 'admin'=>'name'];

    public function __construct(private PamongAssignmentBoardService $board, private AccountResetAudit $audit) {}

    public function accounts(string $type): Builder
    {
        return match ($type) {
            'generus' => Siswa::query(),
            'ortu' => Siswa::whereNotNull('ortu_username')->where('ortu_username', '!=', ''),
            'guru', 'pamong', 'admin' => User::whereHas('role', fn ($q) => $q->where('name', $type === 'pamong' ? User::ROLE_TEACHER : $type)),
            default => abort(404),
        };
    }

    public function directory(string $type, array $filters)
    {
        $query = $this->accounts($type);
        $student = $query->getModel() instanceof Siswa;
        if ($type === 'guru') $query->with('teacherProfile');
        if (isset($filters['q'])) {
            $term = '%'.$filters['q'].'%';
            $query->where(function ($q) use ($type, $term, $student) {
                $q->where(self::NAME[$type], 'like', $term)->orWhere(self::LOGIN[$type], 'like', $term)
                    ->orWhere($type === 'ortu' ? 'phone_wali' : 'phone', 'like', $term);
                if ($type === 'ortu') $q->orWhere('nama', 'like', $term)->orWhere('nis', 'like', $term);
                if (!$student) $q->orWhere('email', 'like', $term);
                if ($type === 'guru') $q->orWhereHas('teacherProfile', fn ($p) => $p->where('name', 'like', $term));
            });
        }
        if (isset($filters['kelompok'])) {
            $group = $filters['kelompok'];
            $query->where(function ($q) use ($group, $type, $student) {
                $q->where('kelompok', $group);
                if ($student) $q->orWhere(fn ($s) => $s->whereNull('kelompok')->where('alamat', $group));
                if ($type === 'guru') $q->orWhereHas('teacherProfile', fn ($p) => $p->where('kelompok', $group));
            });
        }
        switch ($filters['status'] ?? null) {
            case 'active':
                if ($student) $query->where('is_active', true)->whereIn('status', ['active','graduated']);
                else $query->where('status', 'active')->where(fn ($q) => $q->whereNull('locked_until')->orWhere('locked_until', '<=', now()));
                break;
            case 'inactive':
                if ($student) $query->where(fn ($q) => $q->where('is_active', false)->orWhereNotIn('status', ['active','graduated']));
                else $query->where('status', '!=', 'active');
                break;
            case 'locked':
                $student ? $query->whereRaw('1=0') : $query->where('locked_until', '>', now());
                break;
        }
        return $query->orderBy(self::NAME[$type])->orderBy('id')->paginate(20)->appends($filters);
    }

    public function summary(User|Siswa $row, string $type): array
    {
        if ($row instanceof Siswa) {
            $row->load('kelas', 'pamongAssignments.pamong', 'activeKelompokBinaan');
            $attendance = $row->presensi();
            $progress = $row->materiTargetProgress()->where('is_completed', true)->count().' target materi selesai';
        } else {
            $attendance = $row->pamongPresensi();
            $progress = match ($type) {
                'pamong' => Siswa::active()->assignedTo($row->id)->count().' Generus aktif dalam binaan',
                'guru' => 'Rombel: '.(implode(', ', array_map(fn ($r) => TeacherProfile::ROMBELS[$r] ?? $r, $row->teacherProfile?->rombels ?? [])) ?: '—'),
                default => 'Administrasi',
            };
        }
        $total = (clone $attendance)->count();
        $present = $attendance->whereIn('status', ['hadir','terlambat'])->count();
        $history = $this->audit->histories($type === 'generus' ? 'siswa' : $type, [$row->id]);
        return compact('progress', 'total', 'present', 'history');
    }

    private function conflict(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function admin(User $actor): User
    {
        $user = User::lockForUpdate()->findOrFail($actor->id);
        $user->setRelation('role', $user->role()->lockForUpdate()->first());
        abort_unless($user->isActive() && $user->isAdmin() && !$user->isLocked(), 403);
        return $user;
    }

    private function target(string $type, int $id, string $login): Siswa|User
    {
        $row = $this->accounts($type)->lockForUpdate()->findOrFail($id);
        if ($row instanceof User) {
            $row->setRelation('role', $row->role()->lockForUpdate()->first());
            abort_unless($row->role?->name === ($type === 'pamong' ? User::ROLE_TEACHER : $type), 409);
        }
        $field = self::LOGIN[$type];
        abort_unless($login === $row->$field, 409, 'Identitas berubah. Muat ulang daftar.');
        $others = $row->newQuery()->whereKeyNot($id)->where(function ($q) use ($field, $login, $row) {
            $q->whereRaw("lower(trim($field)) = lower(trim(?))", [$login]);
            if ($row instanceof User) $q->orWhere('email', $login)->orWhere('phone', $login);
        });
        if ($others->lockForUpdate()->first(['id'])) $this->conflict('current_username', 'Identitas akun ambigu.');
        return $row;
    }

    public function edit(User $actor, string $type, int $id, array $data): void
    {
        DB::transaction(function () use ($actor, $type, $id, $data) {
            $this->admin($actor);
            $row = $this->target($type, $id, $data['current_username']);
            $row->{self::NAME[$type]} = $data['name'];
            // Staff phones are login identifiers; keep them in the account workflow.
            if ($row instanceof Siswa && array_key_exists('phone', $data)) {
                $row->{$type === 'ortu' ? 'phone_wali' : 'phone'} = $data['phone'];
            }
            abort_unless($row->save(), 500);
        }, 3);
    }

    public function setPassword(User $actor, string $type, int $id, array $data): void
    {
        DB::transaction(function () use ($actor, $type, $id, $data) {
            $admin = $this->admin($actor);
            if (!Hash::check($data['current_password'], $admin->getAuthPassword())) {
                $this->conflict('current_password', 'Kata sandi admin tidak sesuai.');
            }
            $row = $this->target($type, $id, $data['current_username']);
            $role = $type === 'generus' ? 'siswa' : $type;
            $hash = Hash::make($data['password']);
            $this->audit->record($admin, $role, $id, true);
            if ($type === 'guru') {
                app(TeacherAccountReset::class)->applyHash($row, $hash);
            } elseif ($row instanceof User) {
                $row->setRememberToken(Str::random(60));
                abort_unless($row->forceFill(['password'=>$hash, 'plain_password'=>null])->save(), 500);
                $row->tokens()->delete();
            } else {
                $column = $type === 'ortu' ? 'ortu_password' : 'password';
                $row->newQuery()->whereKey($id)->update([$column=>$hash, $column.'_plain'=>null]);
                // Both guards share the token owner. Revoke only unambiguous tokens.
                $other = $role === 'ortu' ? 'siswa' : 'ortu';
                $row->tokens()->select('id','abilities')->chunkById(100, function ($tokens) use ($row, $role, $other) {
                    $ids = $tokens->filter(fn ($t) => in_array($role, (array) $t->abilities, true)
                        && !array_intersect(['*', $other], (array) $t->abilities))->modelKeys();
                    if ($ids) $row->tokens()->whereIn('id', $ids)->delete();
                });
            }
        }, 3);
    }

    public function create(User $actor, array $data): Siswa
    {
        $attributes = Arr::only($data, ['nis','nama','tanggal_lahir','phone','nama_wali','phone_wali','ortu_username','kelompok','school_grade','kelas_id']);
        $hashes = ['password'=>Hash::make($data['password']), 'ortu_password'=>Hash::make($data['ortu_password'])];
        return DB::transaction(function () use ($actor, $attributes, $hashes, $data) {
            // Lock the common admin role before checking even absent identifiers.
            $admin = $this->admin($actor);
            foreach (['nis', 'ortu_username'] as $key) {
                $login = strtolower($attributes[$key]);
                foreach (['nis', 'ortu_username'] as $field) {
                    if (StudentLoginHistory::reserved($field, $login) !== null ||
                        Siswa::whereRaw("lower(trim($field)) = ?", [$login])->lockForUpdate()->first(['id'])) {
                        $this->conflict($key, 'Login sudah digunakan atau dicadangkan. Periksa akun lama.');
                    }
                }
                if (User::whereRaw('lower(trim(username)) = ?', [$login])->orWhere('phone', $login)->lockForUpdate()->first(['id'])) {
                    $this->conflict($key, 'Login bertabrakan dengan akun petugas.');
                }
            }
            $duplicates = Siswa::whereDate('tanggal_lahir', $attributes['tanggal_lahir'])->lockForUpdate()->get(['nama']);
            if ($duplicates->contains(fn ($s) => Str::lower(Str::squish($s->nama)) === Str::lower(Str::squish($attributes['nama'])))) {
                $this->conflict('nama', 'Nama dan tanggal lahir sudah tercatat. Periksa akun lama.');
            }
            if (isset($attributes['kelas_id'])) {
                $class = Kelas::where('is_active', true)->lockForUpdate()->find($attributes['kelas_id']);
                if (!$class || $class->isFull()) $this->conflict('kelas_id', 'Kelas tidak aktif atau penuh.');
            }
            $row = new Siswa($attributes + ['profile_assignment_confirmed_at'=>now()]);
            // Bypass legacy mutators that infer whether a value is already hashed by prefix.
            $row->setRawAttributes($row->getAttributes() + $hashes);
            abort_unless($row->save(), 500);
            $this->board->setPairActive((int) $data['pamong_id'], $row->id, true, $admin);
            if (isset($data['kelompok_binaan_id'])) {
                $group = KelompokBinaan::whereNull('archived_at')->where('pamong_id', $data['pamong_id'])
                    ->lockForUpdate()->find($data['kelompok_binaan_id']);
                if (!$group) $this->conflict('kelompok_binaan_id', 'Kelompok binaan tidak aktif atau berbeda Pamong.');
                $group->anggota()->attach($row->id, ['created_at'=>now(), 'updated_at'=>now()]);
            }
            return $row;
        }, 3);
    }
}
