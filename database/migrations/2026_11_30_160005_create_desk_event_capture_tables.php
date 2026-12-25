<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('desk_pamong_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rule_id')->constrained('desk_attendance_rules');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('presensi_id')->nullable()->constrained('pamong_presensi')->nullOnDelete();
            $table->unsignedInteger('revision');
            $table->unsignedBigInteger('admin_id'); // Same as student entries: 0 for unattended public scans.
            $table->dateTime('captured_at');
            $table->string('method', 10);
            $table->string('status', 16);
            $table->json('evidence')->nullable();
            $table->unique(['rule_id', 'user_id']);
        });
        Schema::create('desk_event_audit', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('rule_id')->index();
            $table->unsignedInteger('revision');
            $table->string('kind', 10);
            $table->unsignedBigInteger('subject_id');
            $table->unsignedBigInteger('entry_id');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('action', 12);
            $table->string('method', 10);
            $table->string('old_status', 16)->nullable();
            $table->string('status', 16);
            $table->text('note')->nullable();
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('desk_event_audit');
        Schema::dropIfExists('desk_pamong_entries');
    }
};
