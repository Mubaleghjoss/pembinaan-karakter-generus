<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('kbm_rapor_versions', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->uuid('original_id')->index();
            $t->uuid('previous_id')->unique();
            $t->longText('snapshot');
            $t->text('reason');
            $t->unsignedBigInteger('created_by');
            $t->dateTime('created_at');
            $t->unsignedBigInteger('verified_by')->nullable();
            $t->dateTime('verified_at')->nullable();
        });
        Schema::create('kbm_followup_contacts', function (Blueprint $t) {
            $t->uuid('task_id')->primary();
            $t->unsignedBigInteger('pamong_id');
            $t->dateTime('contacted_at');
        });
    }

    public function down(): void
    {
        throw new LogicException('Retain KBM audit records; roll back application code only.');
    }
};
