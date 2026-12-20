<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('kbm_duty_corrections', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->unsignedBigInteger('duty_id')->index();
            // A nullable unique slot permits history, never two live proposals.
            $t->unsignedBigInteger('pending_duty_id')->nullable()->unique();
            $t->uuid('lesson_id');
            $t->unsignedBigInteger('teacher_profile_id');
            $t->unsignedBigInteger('guru_id');
            $t->dateTime('before_in');
            $t->dateTime('before_out')->nullable();
            $t->dateTime('proposed_in');
            $t->dateTime('proposed_out');
            $t->text('reason');
            $t->dateTime('requested_at');
            $t->string('status', 12)->index();
            $t->unsignedBigInteger('admin_id')->nullable();
            $t->text('note')->nullable();
            $t->dateTime('reviewed_at')->nullable();
        });
    }
};
