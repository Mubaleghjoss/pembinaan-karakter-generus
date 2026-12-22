<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MobileGuruAccountsTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/admin/accounts/guru';

    private function staff(string $role, string $username): User
    {
        $record = Role::firstOrCreate(['name' => $role], ['display_name' => $role, 'is_active' => true]);
        return User::factory()->create([
            'role_id' => $record->id, 'status' => 'active', 'username' => $username, 'name' => 'Person '.$username,
        ]);
    }

    public function test_only_active_admin_can_search_guru_and_cannot_rename(): void
    {
        $guru = $this->staff(User::ROLE_GURU, 'guru.one');
        $guru->update(['name' => 'Ahmad']);
        $pamong = $this->staff(User::ROLE_TEACHER, 'guru.pamong');
        $admin = $this->staff(User::ROLE_ADMIN, 'guru.admin');
        $inactive = $this->staff(User::ROLE_ADMIN, 'inactive');
        $inactive->update(['status' => 'inactive']);
        $path = self::PATH;
        $this->getJson($path)->assertUnauthorized();
        foreach ([$pamong, $inactive, $guru] as $actor) {
            Sanctum::actingAs($actor);
            $this->getJson($path)->assertForbidden();
            $this->postJson("$path/$guru->id/reset-password", ['confirm' => true, 'current_username' => $guru->username])->assertForbidden();
        }
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/capabilities')->assertOk()
            ->assertJsonPath('data.accounts.guru.can_reset_password', true)
            ->assertJsonPath('data.accounts.guru.can_rename', false);
        foreach (['Ahmad', 'guru.', ''] as $term) {
            $this->getJson("$path?search=$term")->assertOk()->assertExactJson([
                'data' => [[
                    'id' => $guru->id, 'username' => 'guru.one', 'name' => 'Ahmad', 'can_rename' => false,
                    'status_label' => 'Aktif', 'last_login_at' => null, 'login_tracked' => true, 'reset_history' => [],
                ]],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 1,
                    'login_scope' => 'login_or_activity', 'reset_history_available' => true],
            ]);
        }
        $this->patchJson("$path/$guru->id", ['username' => 'changed'])->assertStatus(405);
        $this->assertSame('guru.one', $guru->fresh()->username);
    }

    public function test_reset_requires_strict_confirmation_current_identity_and_guru_role(): void
    {
        $admin = $this->staff(User::ROLE_ADMIN, 'admin.one');
        $guru = $this->staff(User::ROLE_GURU, 'guru.one');
        Sanctum::actingAs($admin);
        $path = self::PATH;
        $url = "$path/$guru->id/reset-password";
        $confirmed = ['confirm' => true, 'admin_password' => 'password'];
        $valid = $confirmed + ['current_username' => $guru->username];
        $this->postJson($url, $confirmed)->assertUnprocessable()->assertJsonValidationErrors('current_username');
        foreach (['true', 1, false] as $value) {
            $this->postJson($url, ['confirm' => $value] + $valid)->assertUnprocessable();
        }
        $this->postJson($url, ['current_username' => 'Guru.one'] + $valid)->assertConflict();
        $this->postJson("$path/$admin->id/reset-password", ['current_username' => $admin->username] + $valid)->assertNotFound();
        $guru->update(['role_id' => $admin->role_id]);
        $this->postJson($url, $valid)->assertNotFound();
        $this->assertSame($guru->password, $guru->fresh()->password);
        $this->assertSame($admin->password, $admin->fresh()->password);
    }

    public function test_reset_revokes_only_target_sessions_and_tokens_and_requires_password_change(): void
    {
        $directory = sys_get_temp_dir().'/guru-'.Str::uuid();
        File::makeDirectory($directory);
        try {
            config(['session.driver' => 'file', 'session.files' => $directory, 'session.encrypt' => false]);
            $admin = $this->staff(User::ROLE_ADMIN, 'admin.one');
            $guru = $this->staff(User::ROLE_GURU, 'guru.one');
            TeacherProfile::create([
                'user_id' => $guru->id, 'name' => $guru->name, 'kelompok' => 'test', 'whatsapp' => '0800',
                'whatsapp_normalized' => '0800'.$guru->id, 'participation_role' => 'main', 'rombels' => ['A'],
                'available_nights' => array_keys(TeacherProfile::NIGHTS), 'consented_at' => now(), 'submitted_at' => now(), 'is_active' => true,
            ]);
            $guru->update(['locked_until' => now()->addHour(), 'failed_login_attempts' => 5, 'password_changed_at' => now()]);
            $guru->createToken('old', ['kbm:guru']);
            $guru->createToken('legacy');
            $admin->createToken('keep');
            $handler = app('session')->driver()->getHandler();
            $target = Str::random(40);
            $other = Str::random(40);
            $key = Auth::guard('web')->getName();
            $handler->write($target, serialize([$key => $guru->id]));
            $handler->write($other, serialize([$key => $admin->id]));
            Sanctum::actingAs($admin);
            $response = $this->postJson(self::PATH."/$guru->id/reset-password", [
                'confirm' => true, 'current_username' => $guru->username, 'admin_password' => 'password',
            ])->assertOk()->assertHeader('Cache-Control', 'no-store, private');
            $password = $response->json('data.temporary_password');
            $response->assertExactJson(['data' => ['temporary_password' => $password]]);
            $fresh = $guru->fresh();
            $this->assertTrue(Hash::check($password, $fresh->password));
            $this->assertNull($fresh->plain_password);
            $this->assertTrue($fresh->must_change_password);
            $this->assertNull($fresh->password_changed_at);
            $this->assertNull($fresh->locked_until);
            $this->assertEquals(0, $fresh->failed_login_attempts);
            $this->assertNotSame($guru->getRememberToken(), $fresh->getRememberToken());
            $this->assertSame(0, $guru->tokens()->count());
            $this->assertSame(1, $admin->tokens()->count());
            $this->assertEmpty($handler->read($target));
            $this->assertNotEmpty($handler->read($other));
            auth()->forgetGuards();
            $this->postJson('/api/v1/login', ['username' => $guru->username, 'password' => $password])
                ->assertOk()->assertJsonPath('user.must_change_password', true);
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
