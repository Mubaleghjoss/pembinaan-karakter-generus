<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('karakter', function (Blueprint $table) {
            $table->foreignId('karakter_luhur_id')->nullable()->index()
                ->constrained('karakter_luhurs')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('karakter', function (Blueprint $table) {
            $table->dropForeign(['karakter_luhur_id']);
            $table->dropIndex(['karakter_luhur_id']);
            $table->dropColumn('karakter_luhur_id');
        });
    }
};
