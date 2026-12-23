<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('desk_attendance_rules', function (Blueprint $table) {
            $table->id();
            $table->string('source_key', 64)->unique();
            $table->char('fingerprint', 64);
            $table->boolean('enabled');
            $table->unsignedSmallInteger('early');
            $table->unsignedSmallInteger('late');
            $table->unsignedSmallInteger('after_end');
            $table->json('methods');
            $table->unsignedInteger('revision');
            $table->unsignedBigInteger('admin_id');
            $table->timestamps();
        });
        Schema::create('desk_attendance_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rule_id')->constrained('desk_attendance_rules');
            $table->foreignId('siswa_id')->constrained('siswa')->cascadeOnDelete();
            $table->foreignId('presensi_id')->nullable()->constrained('presensi')->nullOnDelete();
            $table->unsignedInteger('revision');
            $table->unsignedBigInteger('admin_id');
            $table->dateTime('captured_at');
            $table->string('method', 10);
            $table->string('status', 16);
            $table->json('evidence')->nullable();
            $table->unique(['rule_id', 'siswa_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('desk_attendance_entries');
        Schema::dropIfExists('desk_attendance_rules');
    }
};
