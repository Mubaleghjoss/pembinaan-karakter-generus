<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('siswa_karakter_checklist', function (Blueprint $table) {
            $table->unsignedBigInteger('karakter_luhur_snapshot_id')->nullable();
        });

        // The previous report used the current mapping. Freeze that baseline,
        // including restorable rows. A null snapshot stays unmapped forever.
        DB::table('siswa_karakter_checklist')->update([
            'karakter_luhur_snapshot_id' => DB::table('karakter')
                ->select('karakter_luhur_id')
                ->whereColumn('karakter.id', 'siswa_karakter_checklist.karakter_id'),
        ]);
    }

    public function down(): void
    {
        Schema::table('siswa_karakter_checklist', function (Blueprint $table) {
            $table->dropColumn('karakter_luhur_snapshot_id');
        });
    }
};
