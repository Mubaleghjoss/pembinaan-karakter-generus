<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('teacher_profiles', function (Blueprint $table) {
            $table->dateTime('consented_at')->nullable()->change();
            $table->dateTime('submitted_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('teacher_profiles')->whereNull('submitted_at')->orWhereNull('consented_at')->exists()) {
            throw new RuntimeException('Resolve pending Guru profiles before rollback.');
        }
        Schema::table('teacher_profiles', function (Blueprint $table) {
            $table->dateTime('consented_at')->nullable(false)->change();
            $table->dateTime('submitted_at')->nullable(false)->change();
        });
    }
};
