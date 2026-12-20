<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('kbm_duties', function (Blueprint $t) {
            $t->id();
            $t->uuid('lesson_id');
            $t->unsignedBigInteger('teacher_profile_id');
            $t->unsignedBigInteger('guru_id');
            $t->dateTime('checked_in');
            $t->dateTime('checked_out')->nullable();
            $t->unique(['lesson_id', 'teacher_profile_id']);
            $t->index(['teacher_profile_id', 'checked_out']);
        });
        Schema::create('kbm_replacements', function (Blueprint $t) {
            $t->id();
            $t->uuid('lesson_id')->index();
            $t->uuid('swap_with')->nullable();
            $t->unsignedBigInteger('previous_profile');
            $t->unsignedBigInteger('new_profile');
            $t->unsignedBigInteger('admin_id');
            $t->text('reason');
            $t->longText('previous_state');
            $t->dateTime('created_at');
        });
        Schema::create('kbm_followups', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('assessment_id');
            $t->string('kind', 20);
            $t->date('due');
            $t->unsignedBigInteger('created_by');
            $t->dateTime('completed_at')->nullable();
            $t->unsignedBigInteger('completed_by')->nullable();
            $t->unique(['assessment_id', 'kind']);
        });
        Schema::table('kbm_assessments', function (Blueprint $t) {
            $t->json('rubric')->nullable();
        });
        Schema::create('kbm_rapor', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('siswa_id');
            $t->date('term');
            $t->longText('snapshot');
            $t->unsignedBigInteger('created_by');
            $t->dateTime('created_at');
            $t->unsignedBigInteger('verified_by')->nullable();
            $t->dateTime('verified_at')->nullable();
            $t->unique(['siswa_id', 'term']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Retain KBM records; roll back application code only.');
    }
};
