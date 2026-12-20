<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('kbm_plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('published_term')->nullable()->unique();
            $table->json('settings');
            $table->longText('snapshot');
            $table->foreignId('created_by')->constrained('users');
            $table->foreignId('published_by')->nullable()->constrained('users');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
        Schema::create('kbm_lessons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('plan_id')->constrained('kbm_plans');
            $table->foreignId('session_id')->unique()->constrained('teacher_schedule_sessions');
            $table->json('targets');
        });
        Schema::create('kbm_journals', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('lesson_id')->constrained('kbm_lessons');
            $table->string('owner_type', 10);
            $table->unsignedBigInteger('owner_id');
            $table->string('role', 12);
            $table->text('entry');
            $table->timestamps();
            $table->unique(['lesson_id', 'owner_type', 'owner_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kbm_journals');
        Schema::dropIfExists('kbm_lessons');
        Schema::dropIfExists('kbm_plans');
    }
};
