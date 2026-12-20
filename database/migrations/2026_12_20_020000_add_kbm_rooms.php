<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('kbm_lessons', function (Blueprint $table) {
            $table->json('minutes')->nullable();
        });
        Schema::create('kbm_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('lesson_id')->constrained('kbm_lessons');
            $table->string('grade', 12);
            $table->string('pos', 10);
            $table->unsignedTinyInteger('percent');
            $table->text('notes')->nullable();
            $table->text('handover')->nullable();
            $table->foreignId('guru_id')->constrained('users');
            $table->timestamps();
            $table->unique(['lesson_id', 'grade', 'pos']);
        });
        Schema::create('kbm_assessments', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('lesson_id')->constrained('kbm_lessons');
            $table->foreignId('siswa_id')->constrained('siswa');
            $table->char('target', 64);
            $table->unsignedTinyInteger('rating')->nullable();
            $table->foreignId('guru_id')->constrained('users');
            $table->timestamps();
            $table->index(['siswa_id', 'target']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kbm_assessments');
        Schema::dropIfExists('kbm_deliveries');
        Schema::table('kbm_lessons', fn (Blueprint $table) => $table->dropColumn('minutes'));
    }
};
