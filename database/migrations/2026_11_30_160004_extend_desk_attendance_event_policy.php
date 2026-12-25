<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('desk_attendance_rules', function (Blueprint $table) {
            $table->boolean('is_public')->default(false);
            // Existing student-only rules must not silently gain another audience.
            $table->string('pamong_mode', 12)->default('none');
            $table->json('pamong_ids')->nullable();
            $table->json('officers')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('desk_attendance_rules', function (Blueprint $table) {
            $table->dropColumn(['is_public', 'pamong_mode', 'pamong_ids', 'officers']);
        });
    }
};
