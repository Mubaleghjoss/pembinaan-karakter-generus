<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('mobile_device_tokens', function (Blueprint $t) {
            $t->string('account_role', 12)->nullable();
            $t->unsignedBigInteger('access_token_id')->nullable();
            $t->index(['access_token_id', 'account_role']);
        });
        Schema::create('mobile_notification_preferences', function (Blueprint $t) {
            $t->string('account_role', 12);
            $t->unsignedBigInteger('account_id');
            $t->primary(['account_role', 'account_id']);
            $t->json('settings');
        });
        Schema::create('mobile_notifications', function (Blueprint $t) {
            $t->id();
            $t->string('account_role', 12);
            $t->unsignedBigInteger('account_id');
            $t->char('event_hash', 64);
            $t->string('category', 24);
            $t->string('title', 120);
            $t->string('body', 500);
            $t->string('route', 40);
            $t->unsignedBigInteger('group_id')->nullable();
            $t->timestamp('created_at');
            $t->timestamp('read_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->unique(['account_role', 'account_id', 'event_hash'], 'mobile_event_once');
            $t->index(['account_role', 'account_id', 'deleted_at', 'id'], 'mobile_inbox');
            $t->index(['account_role', 'account_id', 'deleted_at', 'read_at'], 'mobile_badge');
        });
        Schema::create('mobile_notification_deliveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('notification_id')->constrained('mobile_notifications')->cascadeOnDelete();
            $t->unsignedBigInteger('device_id');
            $t->unsignedBigInteger('access_token_id');
            $t->string('status', 16)->default('pending');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('due_at');
            $t->timestamps();
            $t->unique(['notification_id', 'device_id'], 'mobile_device_once');
            $t->index(['status', 'due_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_notification_deliveries');
        Schema::dropIfExists('mobile_notifications');
        Schema::dropIfExists('mobile_notification_preferences');
        Schema::table('mobile_device_tokens', function (Blueprint $t) {
            $t->dropIndex(['access_token_id', 'account_role']);
            $t->dropColumn(['access_token_id', 'account_role']);
        });
    }
};
