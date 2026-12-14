<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mobile_domain_events', function (Blueprint $table) {
            $table->char('event_hash', 64)->primary();
            $table->string('kind', 40);
            $table->unsignedBigInteger('subject');
            $table->string('revision', 64);
            $table->dateTime('expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_domain_events');
    }
};
