<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('mobile_notifications', fn (Blueprint $table) => $table->string('thread_key', 32)->nullable());
    }

    public function down(): void
    {
        Schema::table('mobile_notifications', fn (Blueprint $table) => $table->dropColumn('thread_key'));
    }
};
