<?php

namespace App\Services;

use App\Models\KelompokBinaan;
use App\Models\Siswa;
use App\Models\SiswaKarakterChecklist;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class KelompokBinaanReview
{
    public static function allows(?User $user): bool
    {
        return $user?->isActive() && ($user->isAdmin() || $user->isTeacher());
    }

    public static function studentIds(int $pamongId): Builder
    {
        return DB::table('kelompok_binaan_anggota as anggota')
            ->join('kelompok_binaan as kelompok', 'kelompok.id', '=', 'anggota.kelompok_binaan_id')
            ->whereNull('kelompok.archived_at')
            ->where('kelompok.pamong_id', $pamongId)
            ->select('anggota.siswa_id');
    }

    public static function scope($query, User $user, string $studentColumn = 'siswa_id')
    {
        if (! self::allows($user)) {
            return $query->whereRaw('1 = 0');
        }

        return $user->isAdmin() ? $query : $query->whereIn($studentColumn, self::studentIds($user->id));
    }

    public static function canReview(User $user, int $studentId): bool
    {
        return self::allows($user) && ($user->isAdmin() || self::studentIds($user->id)
            ->where('anggota.siswa_id', $studentId)->exists());
    }

    /** In a write transaction, serialize with member moves and group edits/archive. */
    public static function lockStudentAndCheck(User $user, int $studentId): bool
    {
        if (! self::allows($user) || ! Siswa::query()->select('id')->lockForUpdate()->find($studentId)) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        $membership = DB::table('kelompok_binaan_anggota')->where('siswa_id', $studentId)->lockForUpdate()->first();
        $group = $membership ? KelompokBinaan::query()->lockForUpdate()->find($membership->kelompok_binaan_id) : null;

        return $group && $group->archived_at === null && (int) $group->pamong_id === (int) $user->id;
    }

    /** A transfer grants pending work, not the right to rewrite someone else's verification. */
    public static function canUndo(User $user, SiswaKarakterChecklist $checklist): bool
    {
        return $user->isAdmin() || ($checklist->verified_by !== null && (int) $checklist->verified_by === (int) $user->id);
    }
}
