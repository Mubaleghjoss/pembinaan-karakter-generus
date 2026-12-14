<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kelompok_binaan', function (Blueprint $table) {
            $table->id();
            $table->string('nama', 120);
            $table->foreignId('pamong_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->index(['pamong_id', 'archived_at']);
        });

        Schema::create('kelompok_binaan_anggota', function (Blueprint $table) {
            $table->foreignId('siswa_id')->primary()->constrained('siswa')->cascadeOnDelete();
            $table->foreignId('kelompok_binaan_id')->constrained('kelompok_binaan')->restrictOnDelete();
            $table->timestamps();
            $table->index('kelompok_binaan_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kelompok_binaan_anggota');
        Schema::dropIfExists('kelompok_binaan');
    }
};
