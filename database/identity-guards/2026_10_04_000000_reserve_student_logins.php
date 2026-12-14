<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Opt-in only: stop writers, audit historical identifiers and take a backup first.
// Never cascade deletes: a retired login and its student ID must stay reserved.
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (!in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            throw new RuntimeException('Unsupported identity guard driver');
        }
        $sqlite = $driver === 'sqlite';
        $collation = null;
        if (!$sqlite) {
            $columns = DB::select("SELECT c.COLLATION_NAME AS collation_name, t.ENGINE AS engine FROM information_schema.COLUMNS c JOIN information_schema.TABLES t USING (TABLE_SCHEMA,TABLE_NAME) WHERE c.TABLE_SCHEMA=DATABASE() AND c.TABLE_NAME='siswa' AND c.COLUMN_NAME IN ('nis','ortu_username')");
            $collation = $columns[0]->collation_name ?? '';
            if (count($columns) !== 2 || $columns[0]->engine !== 'InnoDB' || $columns[1]->collation_name !== $collation || !preg_match('/^utf8mb4_[a-z0-9_]+_ci$/i', $collation)) {
                throw new RuntimeException('Require InnoDB and matching case-insensitive utf8mb4 login collations');
            }
        }
        $fields = ['id', 'nis', 'ortu_username'];
        foreach (['nis', 'ortu_username'] as $field) {
            $query = DB::table('siswa')->whereNotNull($field);
            if ((clone $query)->whereRaw("trim($field) = ''")->exists() || $query->selectRaw("lower(trim($field))")->groupByRaw("lower(trim($field))")->havingRaw('count(*) > 1')->exists()) {
                throw new RuntimeException("Resolve blank or ambiguous $field before installing guards");
            }
        }
        Schema::create('student_login_history', function (Blueprint $table) use ($collation) {
            if ($collation) {
                $table->engine = 'InnoDB';
                $table->charset = 'utf8mb4';
                $table->collation = $collation;
            }
            $table->id();
            $table->string('kind', 16);
            $table->string('login');
            $table->string('canonical');
            $table->unsignedBigInteger('student_id');
            $table->timestamp('reserved_at')->useCurrent();
            $table->unique(['kind', 'canonical']);
            $table->index(['student_id', 'kind']);
        });
        foreach ($fields as $field) {
            DB::statement("INSERT INTO student_login_history(kind,login,canonical,student_id) SELECT '$field',$field,lower(trim($field)),id FROM siswa WHERE $field IS NOT NULL");
        }
        foreach (['insert', 'update'] as $event) {
            $body = '';
            if ($event === 'update') {
                $body .= $sqlite ? "SELECT RAISE(ABORT,'immutable student id') WHERE NEW.id <> OLD.id;" : "IF NEW.id <> OLD.id THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='immutable student id'; END IF;";
            }
            foreach ($fields as $field) {
                if ($event === 'update' && $field === 'id') continue;
                $condition = "NEW.$field IS NOT NULL";
                if ($event === 'update') {
                    $condition .= $sqlite ? " AND NEW.$field IS NOT OLD.$field" : " AND NOT (BINARY NEW.$field <=> BINARY OLD.$field)";
                }
                $key = "lower(trim(NEW.$field))";
                $insert = "INSERT INTO student_login_history(kind,login,canonical,student_id) SELECT '$field',NEW.$field,$key,NEW.id";
                // Explicit abort also defeats outer SQLite OR IGNORE / OR REPLACE.
                if ($sqlite) {
                    $body .= "SELECT RAISE(ABORT,'reserved student login') WHERE $condition AND ($key = '' OR EXISTS (SELECT 1 FROM student_login_history WHERE kind='$field' AND canonical=$key)); $insert WHERE $condition;";
                } else {
                    $body .= "IF $condition THEN IF $key = '' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='blank student login'; END IF; $insert; IF ROW_COUNT() <> 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='reserved student login'; END IF; END IF;";
                }
            }
            $handler = $sqlite ? '' : "DECLARE EXIT HANDLER FOR 1062 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='reserved student login';";
            DB::unprepared("CREATE TRIGGER reserve_student_$event AFTER $event ON siswa FOR EACH ROW BEGIN $handler $body END");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Login history cannot safely be discarded by rollback.');
    }
};
