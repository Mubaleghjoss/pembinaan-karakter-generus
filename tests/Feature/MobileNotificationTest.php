<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\MobileDeviceToken;
use App\Models\Siswa;
use App\Models\User;
use App\Services\FcmService;
use App\Services\MobileDeliveryWorker;
use App\Services\MobileNotificationService as Inbox;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MobileNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/notifications';
    private const DEVICE = '/api/v1/mobile/device-token';
    private const TOKEN = 'dummy-device-012345678901234';

    public function createApplication()
    {
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->loadEnvironmentFrom('.env.notification-testing-unused');
        if ($app->configurationIsCached()) {
            throw new \RuntimeException('Config cache forbidden');
        }
        $app->make(Kernel::class)->bootstrap();
        return $app;
    }

    protected function beforeRefreshingDatabase(): void
    {
        if (! app()->environment('testing') || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.driver') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:' || filled(config('database.connections.sqlite.url'))) {
            throw new \RuntimeException('In-memory SQLite only');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        config(['fcm.enabled' => true, 'fcm.inbox' => true, 'fcm.credentials' => null]);
        $this->mock(FcmService::class)->shouldNotReceive('send');
    }

    private function login(string $token): void
    {
        app('auth')->forgetGuards();
        $this->withToken($token);
    }

    private function register(): Siswa
    {
        $s = Siswa::factory()->create();
        $this->login($s->createToken('test', ['siswa', 'mobile-chat'])->plainTextToken);
        $this->postJson(self::DEVICE, ['token' => self::TOKEN, 'platform' => 'android'])->assertOk();
        return $s;
    }

    public function test_inbox_scope_pagination_delete_dedupe_and_rollback(): void
    {
        $this->getJson(self::API)->assertUnauthorized();
        $s = Siswa::factory()->create();
        $u = User::factory()->create(['id' => $s->id, 'status' => 'active']);
        $service = app(Inbox::class);
        DB::beginTransaction();
        $service->enqueue('siswa', $s->id, 'rollback', 'task', 'A', 'B');
        DB::rollBack();
        $this->assertDatabaseCount(Inbox::INBOX, 0);
        $accounts = [['staff', $u->id], ['siswa', $s->id], ['ortu', $s->id]];
        $service->enqueueMany($accounts, 'task:1', 'task', 'A', 'B');
        $service->enqueue('siswa', $s->id, 'task:2', 'task', 'B', 'C');
        $this->login($s->createToken('test', ['siswa'])->plainTextToken);
        $id = $this->getJson(self::API.'?category=task&per_page=1&unread=1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.unread_count', 2)->json('data.0.id');
        $this->getJson(self::API."/$id?target_id=2")->assertOk()->assertJsonStructure(['data' => ['target']])
            ->assertJsonPath('data.target', null)->assertJsonMissingPath('data.account_id')->assertJsonMissingPath('data.event_hash');
        $this->login($s->createToken('test', ['ortu'])->plainTextToken);
        $this->getJson(self::API."/$id")->assertNotFound();
        $this->getJson(self::API.'/unread-count')->assertJsonPath('data.unread_count', 1);
        $this->postJson(self::API."/$id/read")->assertNotFound();
        $this->deleteJson(self::API."/$id")->assertNotFound();
        $this->login($u->createToken('test')->plainTextToken);
        $this->postJson(self::API.'/read-all')->assertJsonPath('data.updated', 1);
        $this->login($s->createToken('test', ['siswa'])->plainTextToken);
        $this->postJson(self::API."/$id/read")->assertJsonPath('data.updated', 1);
        $this->deleteJson(self::API."/$id")->assertOk();
        $this->getJson(self::API."/$id")->assertNotFound();
        $service->enqueue('siswa', $s->id, 'task:2', 'task', 'B', 'C');
        $this->assertDatabaseCount(Inbox::INBOX, 4);
        $this->getJson(self::API)->assertJsonPath('meta.total', 1);
    }

    public function test_search_is_literal_scoped_and_paginated_and_priority_requires_live_recipient(): void
    {
        $s = Siswa::factory()->create();
        $this->login($s->createToken('test', ['siswa'])->plainTextToken);
        $service = app(Inbox::class);
        $accounts = [['siswa', $s->id], ['ortu', $s->id]];
        $service->enqueueMany($accounts, 'a', 'announcement', 'Judul', 'Diskon 50%_!');
        $service->enqueueMany($accounts, 'b', 'task', 'DISKON 50%_!', 'Isi');
        $service->enqueueMany($accounts, 'c', 'task', 'Judul', 'Diskon 5000!');
        $url = self::API.'?per_page=1&q='.rawurlencode('diskon 50%_!');
        $this->getJson($url.'&page=2')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.unread_count', 3)->assertJsonPath('data.0.important', false);
        $this->getJson(self::API.'?q='.str_repeat('x', 101))->assertUnprocessable();
        $this->getJson(self::API.'?important=yes')->assertUnprocessable();
        $id = DB::table('mobile_announcements')->insertGetId([
            'created_by' => 1, 'title' => 'Title', 'body' => 'Text', 'audience' => '{}',
            'event_hash' => hash('sha256', 'a'), 'priority' => 'important',
            'publish_at' => now()->subMinute(), 'published_at' => now()->subMinute(),
        ]);
        $target = DB::table('mobile_announcement_recipients');
        $target->insert(['announcement_id' => $id, 'account_role' => 'ortu', 'account_id' => $s->id]);
        $important = $url.'&important=1&unread=1';
        $this->getJson($important)->assertOk()->assertJsonPath('meta.total', 0);
        $target->insert(['announcement_id' => $id, 'account_role' => 'siswa', 'account_id' => $s->id]);
        $notice = $this->getJson($important)->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.important', true)->assertJsonMissingPath('data.0.event_hash')->json('data.0.id');
        $this->getJson(self::API."/$notice")->assertJsonPath('data.important', true);
        DB::table('mobile_announcements')->where('id', $id)->update(['expires_at' => now()->subSecond()]);
        $this->getJson($important)->assertJsonPath('meta.total', 0);
        $this->getJson(self::API."/$notice")->assertJsonPath('data.important', false)->assertJsonPath('data.target', null);
    }

    public function test_thread_keys_mute_at_enqueue_and_delivery_and_role_isolation(): void
    {
        $s = $this->register();
        $u = User::factory()->create(['status' => 'active']);
        \App\Models\PamongSiswa::create(['siswa_id' => $s->id, 'pamong_id' => $u->id]);
        $direct = 'pamong:'.$u->id;
        $group = \App\Models\ChatGroup::create(['name' => 'Test', 'created_by' => $u->id, 'type' => 'custom', 'is_active' => true]);
        $group->members()->create(['siswa_id' => $s->id, 'joined_at' => now()]);
        $groupKey = 'group:'.$group->id;
        $send = fn () => Chat::create(['sender_user_id' => $u->id, 'receiver_siswa_id' => $s->id, 'message' => 'private']);
        $broadcast = fn () => \App\Models\ChatGroupMessage::create(['chat_group_id' => $group->id, 'sender_user_id' => $u->id, 'message' => 'private']);
        $send();
        $broadcast();
        $this->getJson(self::API.'?category=chat')->assertOk()->assertJsonPath('data.0.thread_key', $groupKey)
            ->assertJsonPath('data.1.thread_key', $direct)->assertJsonMissingPath('data.0.event_hash');
        $prefs = self::API.'/preferences';
        $this->patchJson($prefs, ['thread' => 'ortu:1', 'muted' => true])->assertUnprocessable();
        $this->patchJson($prefs, ['thread' => $direct])->assertUnprocessable();
        foreach ([$direct, $direct, $groupKey] as $key) {
            $this->patchJson($prefs, ['thread' => $key, 'muted' => true])->assertOk();
        }
        $this->getJson($prefs)->assertJsonPath('data.muted_threads', [$direct, $groupKey]);
        $send();
        $broadcast();
        $this->assertDatabaseCount(Inbox::INBOX, 4);
        $this->assertDatabaseCount(Inbox::QUEUE, 2);
        $this->artisan('notifications:deliver')->assertSuccessful();
        $this->assertSame(2, DB::table(Inbox::QUEUE)->where('status', 'skipped')->count());
        $this->patchJson($prefs, ['thread' => $direct, 'muted' => false])->assertJsonPath('data.muted_threads', [$groupKey]);
        $send();
        $this->patchJson($prefs, ['direct_push' => false, 'group_push' => false])->assertOk();
        $send();
        $this->patchJson($prefs, ['thread' => $groupKey, 'muted' => false])->assertOk();
        $broadcast();
        $this->assertDatabaseCount(Inbox::QUEUE, 3);
        $this->login($s->createToken('parent', ['ortu'])->plainTextToken);
        $this->getJson($prefs)->assertJsonPath('data.direct_push', true)->assertJsonPath('data.muted_threads', []);
        $this->getJson(self::API)->assertJsonCount(0, 'data');
        Chat::create(['sender_siswa_id' => $s->id, 'receiver_user_id' => $u->id, 'message' => 'reply']);
        $this->login($u->createToken('staff')->plainTextToken);
        $this->getJson(self::API)->assertJsonPath('data.0.thread_key', 'siswa:'.$s->id);
    }

    public function test_chat_target_revocation_group_scope_and_history(): void
    {
        $s = $this->register();
        $u = User::factory()->create(['status' => 'active']);
        $pair = \App\Models\PamongSiswa::create(['siswa_id' => $s->id, 'pamong_id' => $u->id]);
        Chat::create(['sender_user_id' => $u->id, 'receiver_siswa_id' => $s->id, 'message' => 'private']);
        $direct = $this->getJson(self::API)->assertJsonPath('data.0.target', ['type' => 'chat_pamong', 'id' => $u->id])->json('data.0.id');
        $pair->update(['ended_at' => now()]);
        $this->getJson(self::API."/$direct")->assertJsonPath('data.target', null)->assertJsonPath('data.thread_key', null);
        $this->getJson('/api/v1/mobile/chat/messages?type=pamong&target_id='.$u->id)->assertForbidden();
        $create = fn () => \App\Models\ChatGroup::create(['name' => 'Test', 'created_by' => $u->id, 'type' => 'custom', 'is_active' => true]);
        $group = $create();
        $other = $create();
        $send = fn ($g, $text) => $g->messages()->create(['sender_user_id' => $u->id, 'message' => $text]);
        $send($group, 'earlier');
        $this->travel(1)->minutes();
        $member = $group->members()->create(['siswa_id' => $s->id, 'joined_at' => now()]);
        $send($group, 'first');
        $send($group, 'last');
        $send($other, 'other');
        $notice = $this->getJson(self::API)->assertJsonPath('data.0.target', ['type' => 'chat_group', 'id' => $group->id])->json('data.0.id');
        $path = "/api/v1/mobile/chat/groups/{$group->id}/messages";
        $this->getJson($path.'?per_page=1&page=2')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.message', 'first')->assertJsonMissingPath('data.0.is_read_by');
        $this->getJson($path.'?per_page=101')->assertUnprocessable();
        $this->getJson("/api/v1/mobile/chat/groups/{$other->id}/messages")->assertNotFound();
        $this->login($s->createToken('parent', ['ortu', 'mobile-chat'])->plainTextToken);
        $this->getJson($path)->assertForbidden();
        $this->login($s->createToken('student', ['siswa', 'mobile-chat'])->plainTextToken);
        $member->delete();
        $this->getJson($path)->assertNotFound();
        $this->getJson(self::API."/$notice")->assertJsonPath('data.target', null);
        app(MobileDeliveryWorker::class)->run();
        $this->assertSame(3, DB::table(Inbox::QUEUE)->where('status', 'skipped')->count());
    }

    public function test_android_notification_sounds(): void
    {
        foreach (['chat' => 'chat', 'task' => 'task', 'submission' => 'task', 'verification' => 'success',
            'achievement' => 'success', 'attendance' => 'reminder', 'reminder' => 'reminder',
            'announcement' => 'info', 'material' => 'info'] as $category => $sound) {
            $this->assertSame(['channel_id' => "pkg_{$sound}_v1", 'sound' => "pkg_$sound"], FcmService::androidNotification($category));
        }
        $this->assertSame(['channel_id' => 'pkg_aktivitas', 'sound' => 'default'], FcmService::androidNotification(null));
    }

    public function test_legacy_unbound_device_requires_fresh_registration(): void
    {
        $s = $this->register();
        DB::table('mobile_device_tokens')->update(['account_role' => null, 'access_token_id' => null]);
        $service = app(Inbox::class);
        $service->enqueue('siswa', $s->id, 'before', 'task', 'A', 'B');
        $this->assertDatabaseCount(Inbox::QUEUE, 0);
        $this->postJson(self::DEVICE, ['token' => self::TOKEN, 'platform' => 'android'])->assertOk();
        $service->enqueue('siswa', $s->id, 'before', 'task', 'A', 'B');
        $this->assertDatabaseCount(Inbox::QUEUE, 0);
        $service->enqueue('siswa', $s->id, 'after', 'task', 'A', 'B');
        $this->assertDatabaseCount(Inbox::QUEUE, 1);
    }

    public function test_group_excludes_sender_and_rechecks_membership(): void
    {
        $s = $this->register();
        $u = User::factory()->create();
        $group = \App\Models\ChatGroup::create(['name' => 'Dummy', 'created_by' => $u->id, 'type' => 'custom', 'is_active' => true]);
        $group->members()->create(['user_id' => $u->id, 'joined_at' => now()]);
        $member = $group->members()->create(['siswa_id' => $s->id, 'joined_at' => now()]);
        \App\Models\ChatGroupMessage::create(['chat_group_id' => $group->id, 'sender_user_id' => $u->id, 'message' => 'private']);
        $this->assertDatabaseCount(Inbox::INBOX, 1);
        $member->delete();
        $this->artisan('notifications:deliver')->assertSuccessful();
        $this->assertDatabaseHas(Inbox::QUEUE, ['status' => 'skipped']);
    }

    public function test_unregistered_revokes_only_current_binding_and_missing_schema_is_safe(): void
    {
        $s = $this->register();
        $service = app(Inbox::class);
        $service->enqueue('siswa', $s->id, 'task:1', 'task', 'Task', 'B');
        $this->mock(FcmService::class)->shouldReceive('send')->once()->andReturn(false);
        app(MobileDeliveryWorker::class)->run();
        $this->assertNotNull(MobileDeviceToken::first()->revoked_at);
        $this->assertDatabaseHas(Inbox::QUEUE, ['status' => 'revoked']);
        \Illuminate\Support\Facades\Schema::drop(Inbox::QUEUE);
        $service->enqueue('siswa', $s->id, 'task:2', 'task', 'Task', 'B');
        $this->assertDatabaseCount(Inbox::INBOX, 1);
        $this->getJson(self::API)->assertStatus(503);
    }

    public function test_unregistered_does_not_revoke_same_session_reregistration(): void
    {
        $s = $this->register();
        app(Inbox::class)->enqueue('siswa', $s->id, 'test:race', 'task', 'Task', 'B');
        $this->mock(FcmService::class)->shouldReceive('send')->once()->andReturnUsing(function () {
            $this->postJson(self::DEVICE, ['token' => self::TOKEN, 'platform' => 'android'])->assertOk();
            return false;
        });
        app(MobileDeliveryWorker::class)->run();
        $this->assertNull(MobileDeviceToken::sole()->revoked_at);
        $this->assertDatabaseHas(Inbox::QUEUE, ['status' => 'skipped']);
    }

    public function test_chat_retry_and_generic_payload(): void
    {
        $s = $this->register();
        $sender = User::factory()->create(['status' => 'active']);
        \App\Models\PamongSiswa::create(['siswa_id' => $s->id, 'pamong_id' => $sender->id]);
        $chat = Chat::create(['sender_user_id' => $sender->id, 'receiver_siswa_id' => $s->id, 'message' => 'private']);
        app(Inbox::class)->direct($chat);
        $this->assertDatabaseCount(Inbox::INBOX, 1);
        $this->assertDatabaseCount(Inbox::QUEUE, 1);
        $fake = $this->mock(FcmService::class);
        $fake->shouldReceive('send')->once()->andThrow(new \RuntimeException('temporary'));
        $fake->shouldReceive('send')->once()->with(self::TOKEN, 'PKG', 'Ada pemberitahuan baru. Buka aplikasi.',
            ['notification_id' => (string) DB::table(Inbox::INBOX)->value('id'), 'route' => '/notifications',
                'category' => 'chat', 'action' => 'open_notification'])->andReturn(true);
        $worker = app(MobileDeliveryWorker::class);
        $worker->run();
        $this->assertSame(0, $worker->run());
        $this->travel(2)->minutes();
        $worker->run();
        $this->assertDatabaseHas(Inbox::QUEUE, ['attempts' => 2, 'status' => 'sent']);
        $this->assertNull(MobileDeviceToken::first()->revoked_at);
    }

    public function test_quiet_hours_preferences_and_logout(): void
    {
        $s = $this->register();
        $this->travelTo(now('Asia/Jakarta')->setTime(23, 0));
        $this->patchJson(self::API.'/preferences', ['quiet_start' => '21:00', 'quiet_end' => '06:00', 'categories' => ['task' => false]])
            ->assertOk()->assertJsonPath('data.hide_preview', true);
        $service = app(Inbox::class);
        $service->enqueue('siswa', $s->id, 'a', 'task', 'Task', 'B');
        $service->enqueue('siswa', $s->id, 'b', 'attendance', 'Check', 'C');
        $this->assertDatabaseCount(Inbox::QUEUE, 1);
        $worker = app(MobileDeliveryWorker::class);
        $worker->run();
        $this->assertDatabaseHas(Inbox::QUEUE, ['attempts' => 0, 'status' => 'pending']);
        $this->patchJson(self::API.'/preferences', ['push_enabled' => false])->assertOk();
        $this->travel(8)->hours();
        $worker->run();
        $this->assertDatabaseHas(Inbox::QUEUE, ['status' => 'skipped']);
        $this->postJson('/api/v1/logout')->assertOk();
        $this->assertNotNull(MobileDeviceToken::first()->revoked_at);
    }

    public function test_reassignment_cannot_receive_old_push_and_disabled_is_inbox_only(): void
    {
        $s = $this->register();
        $service = app(Inbox::class);
        $service->enqueue('siswa', $s->id, 'a', 'task', 'Task', 'B');
        $this->login($s->createToken('test', ['ortu'])->plainTextToken);
        $this->postJson(self::DEVICE, ['token' => self::TOKEN, 'platform' => 'android'])->assertOk();
        app(MobileDeliveryWorker::class)->run();
        $this->assertDatabaseHas(Inbox::QUEUE, ['status' => 'skipped']);
        config(['fcm.enabled' => false]);
        $service->enqueue('ortu', $s->id, 'b', 'task', 'Task', 'B');
        $this->assertDatabaseCount(Inbox::INBOX, 2);
        $this->assertDatabaseCount(Inbox::QUEUE, 1);
    }
}
