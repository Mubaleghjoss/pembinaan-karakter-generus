<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('binaan_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('siswa_id')->index();
            $table->unsignedBigInteger('pamong_id');
            $table->unsignedBigInteger('kelompok_id')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedBigInteger('ended_by')->nullable();
        });
    }

    public function down(): void
    {
        throw new LogicException('Riwayat binaan tidak boleh dihapus otomatis.');
    }
};
