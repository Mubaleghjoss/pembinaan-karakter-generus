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

class MobileAccountFollowupsTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/admin/accounts';

    private function staff(string $role): User
    {
        $record = Role::firstOrCreate(['name' => $role], ['display_name' => $role, 'is_active' => true]);
        return User::factory()->create(['role_id' => $record->id, 'name' => 'Test '.$role, 'password' => Hash::make(' test secret ')]);
    }

    public function test_filters_use_the_correct_login_and_account_state(): void
    {
        Sanctum::actingAs($this->staff(User::ROLE_ADMIN));
        $path = self::PATH;
        foreach (['pamong' => User::ROLE_TEACHER, 'guru' => User::ROLE_GURU] as $role => $value) {
            $locked = $this->staff($value);
            $locked->update(['locked_until' => now()->addHour(), 'last_login_at' => now()]);
            $disabled = $this->staff($value);
            $disabled->update(['status' => 'inactive', 'locked_until' => now()->subMinute()]);
            $this->getJson("$path/$role?status=locked")->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $locked->id)->assertJsonPath('data.0.status_label', 'Terkunci');
            foreach (['never', 'inactive'] as $status) {
                $this->getJson("$path/$role?status=$status")->assertOk()->assertJsonCount(1, 'data')
                    ->assertJsonPath('data.0.id', $disabled->id)->assertJsonPath('data.0.login_tracked', true);
            }
        }
        $row = Siswa::factory()->inactive()->create(['ortu_username' => 'wali-a', 'ortu_last_login_at' => now()]);
        Siswa::factory()->create(['ortu_username' => 'wali-b']);
        $class = $row->kelas_id;
        foreach (['siswa', 'ortu'] as $role) {
            $this->getJson("$path/$role?kelas=$class&status=inactive")->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $row->id)->assertJsonPath('data.0.status_label', 'Nonaktif')
                ->assertJsonPath('data.0.last_login_at', $role === 'ortu' ? $row->fresh()->ortu_last_login_at->toISOString() : null);
            $this->getJson("$path/$role?kelas=$class&status=never")->assertOk()->assertJsonCount($role === 'ortu' ? 0 : 1, 'data');
            $this->getJson("$path/$role?status=locked")->assertOk()->assertJsonCount(0, 'data');
        }
        $this->getJson("$path/guru?status=unknown")->assertUnprocessable();
        $this->getJson("$path/pamong?kelas=1")->assertUnprocessable();
    }

    public function test_neither_reset_endpoint_accepts_missing_password_for_any_role(): void
    {
        Sanctum::actingAs($this->staff(User::ROLE_ADMIN));
        $guru = $this->staff(User::ROLE_GURU);
        $pamong = $this->staff(User::ROLE_TEACHER);
        $row = Siswa::factory()->create(['nis' => '00120', 'ortu_username' => 'wali-a', 'ortu_password' => 'old']);
        foreach ([
            'guru' => [$guru, $guru->username, 'password'],
            'pamong' => [$pamong, $pamong->username, 'password'],
            'siswa' => [$row, $row->nis, 'password'],
            'ortu' => [$row, $row->ortu_username, 'ortu_password'],
        ] as $role => [$target, $login, $column]) {
            $token = $target->createToken('keep', [$role])->accessToken;
            foreach (['reset-password', 'reset-verified'] as $endpoint) {
                $this->postJson(self::PATH."/$role/$target->id/$endpoint", [
                    'confirm' => true, 'current_username' => $login,
                ])->assertUnprocessable()->assertJsonValidationErrors('admin_password')->assertJsonMissingPath('data.temporary_password');
                $this->assertSame($target->$column, $target->fresh()->$column);
                $this->assertModelExists($token);
            }
        }
        $this->assertDatabaseMissing('pamong_activity_logs', ['action' => 'admin_account_password_reset']);
    }

    public function test_supplied_identity_must_match_the_role_specific_login(): void
    {
        Sanctum::actingAs($this->staff(User::ROLE_ADMIN));
        $pamong = $this->staff(User::ROLE_TEACHER);
        $row = Siswa::factory()->create(['nis' => '00120', 'ortu_username' => 'wali-a']);
        foreach (['pamong' => [$pamong, strtoupper($pamong->username)], 'siswa' => [$row, '120'], 'ortu' => [$row, '00120']] as $role => [$target, $stale]) {
            foreach (['reset-password', 'reset-verified'] as $endpoint) {
                $this->postJson(self::PATH."/$role/$target->id/$endpoint", [
                    'confirm' => true, 'admin_password' => ' test secret ', 'current_username' => $stale,
                ])->assertConflict();
            }
        }
        $this->assertDatabaseMissing('pamong_activity_logs', ['action' => 'admin_account_password_reset']);
    }

    public function test_verification_and_role_scoped_history_do_not_disclose_credentials(): void
    {
        $admin = $this->staff(User::ROLE_ADMIN);
        Sanctum::actingAs($admin);
        $row = Siswa::factory()->create(['ortu_username' => 'wali-a', 'ortu_password' => 'old']);
        $path = self::PATH;
        $url = "$path/ortu/$row->id";
        $confirm = ['confirm' => true];
        foreach (['reset-password', 'reset-verified'] as $endpoint) {
            $this->postJson("$url/$endpoint", $confirm + ['admin_password' => 'old'])
                ->assertUnprocessable()->assertJsonValidationErrors('admin_password');
            $this->postJson("$url/$endpoint?admin_password=invalid", $confirm + ['admin_password' => ' test secret '])
                ->assertUnprocessable()->assertJsonValidationErrors('admin_password')->assertDontSee('test secret');
        }
        $this->assertSame($row->ortu_password, $row->fresh()->ortu_password);
        $this->assertDatabaseMissing('pamong_activity_logs', ['action' => 'admin_account_password_reset']);
        $times = [];
        for ($i = 0; $i < 4; $i++) {
            $this->travel(1)->seconds();
            $endpoint = $i % 2 === 0 ? 'reset-password' : 'reset-verified';
            $secret = $this->postJson("$url/$endpoint", $confirm + ['admin_password' => ' test secret ', 'current_username' => 'wali-a'])
                ->assertOk()->json('data.temporary_password');
            $this->assertTrue(Hash::check($secret, $row->fresh()->ortu_password));
            $audit = PamongActivityLog::where('action', 'admin_account_password_reset')->latest('id')->firstOrFail();
            $this->assertSame(['role' => 'ortu', 'account_id' => $row->id, 'verified' => true], $audit->metadata);
            $this->assertStringNotContainsString($secret, $audit->toJson());
            $this->assertStringNotContainsString('test secret', $audit->toJson());
            array_unshift($times, ['at' => $audit->created_at->toISOString(), 'admin' => $admin->name]);
        }
        $this->getJson("$path/ortu")->assertOk()->assertJsonPath('data.0.reset_history', array_slice($times, 0, 3));
        $this->getJson("$path/siswa")->assertOk()->assertJsonPath('data.0.reset_history', []);
    }

    public function test_failed_audit_rolls_back_legacy_reset(): void
    {
        Sanctum::actingAs($this->staff(User::ROLE_ADMIN));
        $target = $this->staff(User::ROLE_TEACHER);
        PamongActivityLog::creating(fn () => false);
        $this->postJson(self::PATH."/pamong/$target->id/reset-password", [
            'confirm' => true, 'admin_password' => ' test secret ',
        ])->assertStatus(503);
        $this->assertSame($target->password, $target->fresh()->password);
    }
}
