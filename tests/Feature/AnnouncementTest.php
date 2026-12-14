<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Siswa;
use App\Models\User;
use App\Services\AnnouncementService;
use App\Services\MobileDeliveryWorker;
use App\Services\MobileNotificationService as Inbox;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AnnouncementTest extends MobileNotificationTest
{
    private const ADMIN = '/api/v1/admin/announcements';
    private const LISTING = '/api/v1/announcements';

    private function adminAccount(): User
    {
        $role = Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'admin', 'permissions' => []]);
        return User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }

    private function token($user, $role = '*'): void
    {
        app('auth')->forgetGuards();
        $this->withToken($user->createToken('test', [$role])->plainTextToken);
    }

    public function test_announcement_scope_and_reads(): void
    {
        Storage::fake('local');
        $s = Siswa::factory()->create();
        $this->getJson(self::LISTING)->assertUnauthorized();
        $this->token($s, 'siswa');
        $this->getJson(self::ADMIN)->assertForbidden();
        $admin = $this->adminAccount();
        $this->token($admin);
        $data = ['title'=>'A', 'body'=>'Private', 'priority'=>'normal', 'audience'=>['type'=>'individual','role'=>'ortu','target_id'=>$s->id]];
        $this->postJson(self::ADMIN.'/preview', $data)->assertJsonPath('data.total', 1);
        $this->postJson(self::ADMIN, $data + ['link'=>'javascript:alert(1)'])->assertUnprocessable();
        $id = $this->postJson(self::ADMIN, $data + ['pdf'=>UploadedFile::fake()->createWithContent('file.pdf', "%PDF-1.4\n")])->assertOk()->json('data.id');
        $this->postJson(self::ADMIN."/$id", ['link'=>'https://example.org/test'] + $data)->assertOk();
        $this->assertDatabaseCount(Inbox::INBOX, 0);
        $this->postJson(self::ADMIN."/$id/publish")->assertOk();
        $this->postJson(self::ADMIN."/$id/publish")->assertConflict();
        $this->assertDatabaseCount(Inbox::INBOX, 1);
        $this->token($s, 'siswa');
        $this->getJson(self::LISTING."/$id")->assertNotFound();
        $this->getJson(self::LISTING."/$id/files/pdf")->assertNotFound();
        $this->token($s, 'ortu');
        $this->getJson(self::LISTING)->assertJsonPath('meta.unread_count', 1);
        $this->getJson(self::LISTING."/$id/files/pdf")->assertOk();
        $this->postJson(self::LISTING."/$id/read")->assertJsonPath('data.updated', 1);
        $this->postJson(self::LISTING.'/read-all')->assertJsonPath('data.updated', 0);
        $this->getJson('/api/v1/notifications/unread-count')->assertJsonPath('data.unread_count', 0);
        $this->token($admin);
        $this->getJson(self::ADMIN."/$id/stats")->assertJsonPath('data.read', 1);
    }

    public function test_management_requires_active_admin_with_staff_token_and_read_is_role_scoped(): void
    {
        $admin = $this->adminAccount();
        $s = Siswa::factory()->create(['id' => $admin->id]);
        $this->token($admin);
        $draft = ['title' => 'Test', 'body' => 'Private', 'priority' => 'normal',
            'audience' => ['type' => 'individual', 'role' => 'siswa', 'target_id' => $s->id]];
        $id = $this->postJson(self::ADMIN, $draft)->assertOk()->json('data.id');
        $this->getJson(self::ADMIN."/$id")->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson(self::ADMIN.'/preview', ['audience' => ['type' => 'pamong', 'role' => 'staff', 'target_id' => $admin->id]])->assertUnprocessable();
        foreach ([[$admin, 'mobile-chat'], [$s, 'ortu'], [$s, 'siswa']] as [$actor, $role]) {
            $this->token($actor, $role);
            $this->getJson(self::ADMIN."/$id")->assertForbidden();
            $this->getJson(self::ADMIN."/$id/stats")->assertForbidden();
            $this->getJson(self::ADMIN."/$id/files/pdf")->assertForbidden();
            $this->postJson(self::ADMIN."/$id", $draft)->assertForbidden();
            $this->postJson(self::ADMIN."/$id/publish")->assertForbidden();
        }
        app('auth')->forgetGuards();
        $this->withToken($s->createToken('ambiguous', ['siswa', 'ortu'])->plainTextToken);
        $this->getJson(self::LISTING)->assertForbidden();
        $this->token($admin);
        $this->postJson(self::ADMIN."/$id/publish")->assertOk();
        $this->artisan('notifications:announcements')->assertSuccessful();
        $this->getJson(self::LISTING."/$id")->assertNotFound();
        $this->token($s, 'ortu');
        $this->postJson(self::LISTING."/$id/read")->assertNotFound();
        $this->postJson(self::LISTING.'/read-all')->assertJsonPath('data.updated', 0);
        $this->token($s, 'siswa');
        $this->getJson(self::LISTING.'/unread-count')->assertJsonPath('data.unread_count', 1);
        $notice = $this->getJson('/api/v1/notifications')->assertJsonPath('data.0.announcement_id', $id)
            ->assertJsonPath('data.0.target', ['type' => 'announcement', 'id' => $id])->json('data.0.id');
        $this->getJson(self::LISTING."/$id")->assertOk()->assertJsonPath('data.id', $id);
        \Illuminate\Support\Facades\DB::table('mobile_announcements')->where('id', $id)->update(['expires_at' => now()]);
        $this->getJson('/api/v1/notifications/'.$notice)->assertJsonPath('data.target', null)->assertJsonPath('data.announcement_id', null);
    }

    public function test_announcement_web_and_audiences(): void
    {
        $this->withoutVite();
        $admin = $this->adminAccount();
        $s = Siswa::factory()->create();
        \App\Models\PamongSiswa::create(['pamong_id'=>$admin->id, 'siswa_id'=>$s->id]);
        $this->actingAs($admin, 'web')->get('/admin/announcements')->assertOk()->assertSee('Simpan draf');
        $this->postJson('/admin/announcements/preview', ['audience'=>['type'=>'pamong','role'=>'ortu','target_id'=>$admin->id]])->assertJsonPath('data.total', 1);
        $this->postJson('/admin/announcements/preview', ['audience'=>['type'=>'all']])->assertJsonPath('data.roles.ortu', 1);
        $this->post('/admin/announcements', ['title'=>'Web','body'=>'Sample','priority'=>'normal','audience'=>['type'=>'role','role'=>'siswa']])->assertRedirect();
        $this->get('/admin/announcements/1')->assertOk()->assertSee('Terbitkan draf');
        $this->actingAs(User::factory()->create(['status'=>'inactive']), 'web')->postJson('/admin/announcements/1/publish')->assertForbidden();
    }

    public function test_announcement_schedule_and_expiry(): void
    {
        $s = Siswa::factory()->create(['school_grade'=>'smp_7']);
        $this->token($s, 'siswa');
        $this->postJson('/api/v1/mobile/device-token', ['token'=>'dummy-device-012345678901234','platform'=>'android'])->assertOk();
        $this->token($this->adminAccount());
        $id = $this->postJson(self::ADMIN, ['title'=>'A','body'=>'B','priority'=>'important','audience'=>['type'=>'grade','role'=>'siswa','grade'=>'smp_7']])->assertOk()->json('data.id');
        $schedule = ['publish_at'=>now()->addMinutes(2)->format('Y-m-d\TH:i'),'expires_at'=>now()->addMinutes(3)->format('Y-m-d\TH:i')];
        DB::beginTransaction();
        $this->postJson(self::ADMIN."/$id/publish")->assertOk();
        DB::rollBack();
        $this->postJson(self::ADMIN."/$id/publish", $schedule)->assertOk();
        $this->assertDatabaseCount(Inbox::INBOX, 0);
        $missed = \App\Models\MobileAnnouncement::findOrFail($id)->replicate();
        $missed->publish_at = now()->subMinutes(6);
        $missed->expires_at = null;
        $missed->save();
        $this->assertSame('missed', $missed->state);
        $this->travel(2)->minutes();
        $late = $missed->replicate();
        $late->publish_at = now()->startOfMinute()->subMinutes(5);
        $late->audience = ['type' => 'role', 'role' => 'staff'];
        $late->save();
        $this->assertSame('scheduled', $late->state);
        app(AnnouncementService::class)->tick();
        $this->assertSame('published', $late->refresh()->state);
        $this->assertNull($missed->refresh()->published_at);
        app(AnnouncementService::class)->tick();
        $this->assertDatabaseCount(Inbox::QUEUE, 1);
        $this->travel(1)->minutes();
        app(MobileDeliveryWorker::class)->run();
        $this->assertDatabaseHas(Inbox::QUEUE, ['status'=>'skipped']);
        $this->token($s, 'siswa');
        $this->getJson(self::LISTING."/$id")->assertNotFound();
    }
}
