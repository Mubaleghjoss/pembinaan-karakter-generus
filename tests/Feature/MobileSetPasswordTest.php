<?php

namespace Tests\Feature;

use App\Models\PamongActivityLog;
use App\Models\Role;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MobileSetPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/admin/accounts';
    private const BODY = ['current_username' => 'pamong.one', 'new_password' => ' chosen-secret '];

    private function staff(string $role, string $login): User
    {
        $record = Role::firstOrCreate(['name' => $role], ['display_name' => $role, 'is_active' => true]);
        return User::factory()->create(['role_id' => $record->id, 'status' => 'active', 'username' => $login]);
    }

    public function test_session_only_changes_are_scoped_and_audited_without_disclosing_credentials(): void
    {
        $admin = $this->staff(User::ROLE_ADMIN, 'admin.one');
        $auth = $admin->createToken('admin');
        $this->withToken($auth->plainTextToken);
        $guru = $this->staff(User::ROLE_GURU, 'guru.one');
        $guru->update(['locked_until' => now()->addHour(), 'failed_login_attempts' => 5, 'password_changed_at' => now()]);
        $pamong = $this->staff(User::ROLE_TEACHER, 'pamong.one');
        $row = Siswa::factory()->create(['nis' => '00120', 'ortu_username' => 'wali.one', 'ortu_password' => 'old']);
        $shared = $row->createToken('shared', ['siswa', 'ortu'])->accessToken;
        $parent = $row->createToken('parent', ['ortu'])->accessToken;
        foreach ([
            'guru' => [$guru, $guru->username, 'password', 'plain_password'],
            'pamong' => [$pamong, $pamong->username, 'password', 'plain_password'],
            'siswa' => [$row, $row->nis, 'password', 'password_plain'],
            'ortu' => [$row, $row->ortu_username, 'ortu_password', 'ortu_password_plain'],
        ] as $role => [$target, $login, $column, $plain]) {
            $token = $target->createToken('old', [$role])->accessToken;
            $secret = " chosen-secret-$role ";
            $this->postJson(self::PATH."/$role/$target->id/set-password", [
                'current_username' => $login, 'new_password' => $secret,
            ])->assertOk()->assertExactJson(['data' => ['updated' => true]])->assertHeader('Cache-Control', 'no-store, private');
            $fresh = $target->fresh();
            $this->assertTrue(Hash::check($secret, $fresh->$column));
            $this->assertNull($fresh->$plain);
            $this->assertModelMissing($token);
            $this->assertModelExists($shared);
            if ($role === 'siswa') {
                $this->assertModelExists($parent);
                $this->assertSame($row->ortu_password, $fresh->ortu_password);
            }
            $audit = PamongActivityLog::where('action', 'admin_account_password_reset')->latest('id')->firstOrFail();
            $this->assertEquals($admin->id, $audit->user_id);
            $this->assertSame(['role' => $role, 'account_id' => $target->id, 'verified' => false], $audit->metadata);
            $this->assertStringNotContainsString('chosen-secret', $audit->toJson());
            $this->assertFalse(request()->has('new_password'));
        }
        $this->assertModelMissing($parent);
        $this->assertTrue(Hash::check(' chosen-secret-siswa ', $row->fresh()->password));
        $this->assertModelExists($auth->accessToken);
        $fresh = $guru->fresh();
        $this->assertTrue($fresh->must_change_password);
        $this->assertNull($fresh->password_changed_at);
        $this->assertNull($fresh->locked_until);
        $this->assertEquals(0, $fresh->failed_login_attempts);
        $this->assertNotSame($guru->getRememberToken(), $fresh->getRememberToken());
    }

    public function test_rejects_wrong_identity_wrong_role_and_ambiguous_login(): void
    {
        $admin = $this->staff(User::ROLE_ADMIN, 'admin.one');
        Sanctum::actingAs($admin);
        $target = $this->staff(User::ROLE_TEACHER, 'pamong.one');
        $row = Siswa::factory()->create(['nis' => '00120', 'ortu_username' => 'wali.one']);
        foreach (['pamong' => [$target, 'Pamong.one'], 'siswa' => [$row, '120'], 'ortu' => [$row, '00120']] as $role => [$account, $login]) {
            $this->postJson(self::PATH."/$role/$account->id/set-password", ['current_username' => $login] + self::BODY)->assertConflict();
        }
        $this->postJson(self::PATH."/guru/$target->id/set-password", self::BODY)->assertNotFound();
        $admin->update(['email' => $target->username]);
        $this->postJson(self::PATH."/pamong/$target->id/set-password", self::BODY)->assertUnprocessable();
        $this->assertSame($target->password, $target->fresh()->password);
        $this->assertDatabaseMissing('pamong_activity_logs', ['action' => 'admin_account_password_reset']);
    }

    public function test_requires_current_active_admin_and_unrevoked_session(): void
    {
        $admin = $this->staff(User::ROLE_ADMIN, 'admin.one');
        $target = $this->staff(User::ROLE_TEACHER, 'pamong.one');
        $url = self::PATH."/pamong/$target->id/set-password";
        $this->postJson($url, self::BODY)->assertUnauthorized();
        Sanctum::actingAs($target);
        $this->postJson($url, self::BODY)->assertForbidden();
        $token = $admin->createToken('revoked')->accessToken;
        $this->actingAs($admin->withAccessToken($token), 'sanctum');
        $token->delete();
        $this->postJson($url, self::BODY)->assertUnauthorized();
        Sanctum::actingAs($admin);
        User::whereKey($admin->id)->update(['status' => 'inactive']);
        $this->postJson($url, self::BODY)->assertForbidden();
        User::whereKey($admin->id)->update(['status' => 'active', 'role_id' => $target->role_id]);
        $this->postJson($url, self::BODY)->assertForbidden();
        $this->assertSame($target->password, $target->fresh()->password);
    }

    public function test_json_only_strict_inputs_and_byte_limits_are_rate_limited(): void
    {
        Sanctum::actingAs($this->staff(User::ROLE_ADMIN, 'admin.one'));
        $target = $this->staff(User::ROLE_TEACHER, 'pamong.one');
        $url = self::PATH."/pamong/$target->id/set-password";
        foreach (['1234567', '        ', ' PAMONG.ONE ', str_repeat('é', 37), "invalid\0value", 12345678] as $bad) {
            $this->postJson($url, ['new_password' => $bad] + self::BODY)->assertUnprocessable()->assertJsonValidationErrors('new_password');
        }
        $this->postJson($url, ['new_password' => 'chosen-secret'])->assertUnprocessable()->assertJsonValidationErrors('current_username')->assertDontSee('chosen-secret');
        $this->postJson($url.'?new_password=chosen-secret', self::BODY)->assertUnprocessable()->assertDontSee('chosen-secret');
        $this->postJson($url, self::BODY + ['admin_password' => 'other-secret'])->assertUnprocessable()->assertDontSee('other-secret');
        $this->post($url, self::BODY, ['Accept' => 'application/json'])->assertUnprocessable()->assertDontSee('chosen-secret');
        $this->postJson($url, self::BODY)->assertStatus(429);
        $this->assertSame($target->password, $target->fresh()->password);
        $this->travel(61)->seconds();
        $this->postJson($url, ['new_password' => str_repeat('é', 36)] + self::BODY)->assertOk();
    }

    public function test_failed_audit_rolls_back_the_password_and_preserves_tokens(): void
    {
        Sanctum::actingAs($this->staff(User::ROLE_ADMIN, 'admin.one'));
        $target = $this->staff(User::ROLE_TEACHER, 'pamong.one');
        $token = $target->createToken('keep')->accessToken;
        PamongActivityLog::creating(fn () => false);
        $this->postJson(self::PATH."/pamong/$target->id/set-password", self::BODY)->assertStatus(503)->assertDontSee('chosen-secret');
        $this->assertSame($target->password, $target->fresh()->password);
        $this->assertModelExists($token);
    }
}
