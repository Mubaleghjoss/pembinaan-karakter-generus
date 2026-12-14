<?php

namespace App\Support;

use App\Models\Siswa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class StudentLoginHistory
{
    public static function ready(): bool
    {
        if (config('app.student_identity_reviewed') !== true || !Schema::hasTable('student_login_history')) return false;
        $triggers = match (DB::getDriverName()) {
            'sqlite' => DB::table('sqlite_master')->where('type', 'trigger')->where('tbl_name', 'siswa')->select('name'),
            'mysql', 'mariadb' => DB::table('information_schema.TRIGGERS')->whereRaw('TRIGGER_SCHEMA = DATABASE()')
                ->where('EVENT_OBJECT_TABLE', 'siswa')->select('TRIGGER_NAME as name'),
            default => null,
        };
        return $triggers && !array_diff(['reserve_student_insert', 'reserve_student_update'], $triggers->get()->pluck('name')->all())
            && collect(Schema::getIndexes('student_login_history'))->contains(fn ($i) => $i['unique'] && $i['columns'] === ['kind', 'canonical']);
    }

    public static function reserved(string $field, string $login): ?int
    {
        if (!Schema::hasTable('student_login_history')) return null;
        return DB::table('student_login_history')->where('kind', $field)
            ->whereRaw('canonical = lower(trim(?))', [$login])->value('student_id');
    }

    // Historical NIS is for imports only. Authentication must use current values.
    public static function forImport(string $nis): ?Siswa
    {
        $id = self::reserved('nis', $nis);
        return $id === null ? Siswa::where('nis', $nis)->first() : Siswa::find($id);
    }

    public static function qrSeed(Siswa $student): string
    {
        if (!Schema::hasTable('student_login_history')) return $student->nis;
        return DB::table('student_login_history')->where('student_id', $student->id)
            ->where('kind', 'nis')->orderBy('id')->value('login') ?? $student->nis;
    }
}
