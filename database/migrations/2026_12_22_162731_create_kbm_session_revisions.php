<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('kbm_session_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('lesson_id')->constrained('kbm_lessons');
            $table->unsignedInteger('revision');
            $table->dateTime('before_start');
            $table->dateTime('before_end');
            $table->dateTime('after_start');
            $table->dateTime('after_end');
            $table->foreignId('admin_id')->constrained('users');
            $table->text('reason');
            $table->text('previous_confirmation');
            $table->dateTime('created_at');
            $table->unique(['lesson_id', 'revision']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Retain KBM revision history; roll back application code only.');
    }
};
