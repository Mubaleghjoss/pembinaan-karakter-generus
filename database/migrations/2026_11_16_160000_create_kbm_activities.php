<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kbm_activities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type', 24);
            $table->string('title', 120);
            $table->string('location', 160)->nullable();
            $table->date('date')->index();
            $table->time('start_time');
            $table->time('end_time');
            $table->json('audiences');
            $table->string('grade', 12)->nullable();
            $table->unsignedInteger('revision');
            $table->timestamp('cancelled_at')->nullable();
            $table->char('active_key', 64)->nullable()->unique();
            $table->timestamps();
        });
        Schema::create('kbm_activity_revisions', function (Blueprint $table) {
            $table->foreignUuid('activity_id')->constrained('kbm_activities');
            $table->unsignedInteger('revision');
            $table->primary(['activity_id', 'revision']);
            $table->unsignedBigInteger('actor_id');
            $table->json('snapshot');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kbm_activity_revisions');
        Schema::dropIfExists('kbm_activities');
    }
};
