<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mobile_announcements', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('created_by');
            $t->string('title', 120);
            $t->text('body');
            $t->string('priority', 12);
            $t->text('link')->nullable();
            $t->string('image')->nullable();
            $t->string('pdf')->nullable();
            $t->json('audience');
            $t->dateTime('publish_at')->nullable();
            $t->dateTime('expires_at')->nullable();
            $t->dateTime('published_at')->nullable();
            $t->char('event_hash', 64)->nullable()->unique();
            $t->timestamps();
            $t->index(['published_at', 'publish_at']);
        });
        Schema::create('mobile_announcement_recipients', function (Blueprint $t) {
            $t->id();
            $t->foreignId('announcement_id')->constrained('mobile_announcements');
            $t->string('account_role', 12);
            $t->unsignedBigInteger('account_id');
            $t->dateTime('read_at')->nullable();
            $t->unique(['announcement_id', 'account_role', 'account_id'], 'announcement_target');
            $t->index(['account_role', 'account_id', 'read_at'], 'announcement_reader');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_announcement_recipients');
        Schema::dropIfExists('mobile_announcements');
    }
};
