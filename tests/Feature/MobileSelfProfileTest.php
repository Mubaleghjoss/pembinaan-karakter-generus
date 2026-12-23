<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MobileSelfProfileTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/account/profile';

    private function loginAs(User|Siswa $owner, array $abilities): static
    {
        app('auth')->forgetGuards();

        return $this->withToken($owner->createToken('profile', $abilities)->plainTextToken);
    }

    private function staff(string $role): User
    {
        $record = Role::firstOrCreate(['name' => $role], ['display_name' => $role, 'is_active' => true]);

        return User::factory()->create(['role_id' => $record->id, 'must_change_password' => false]);
    }

    public function test_staff_can_complete_only_their_own_name(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->patchJson(self::URL, ['name' => 'Test'])->assertUnauthorized();
        $other = $this->staff(User::ROLE_ADMIN);
        foreach ([User::ROLE_ADMIN, User::ROLE_TEACHER, User::ROLE_PKG_MANAGER] as $role) {
            $user = $this->staff($role);
            $fields = $this->loginAs($user, ['*'])->getJson(self::URL.'?id='.$other->id)->assertOk()->json('data.fields');
            $this->assertSame(['username', 'name', 'phone', 'email'], array_column($fields, 'key'));
            $this->assertSame([false, true, false, false], array_column($fields, 'editable'));
            $this->assertSame($user->username, $fields[0]['value']);
            foreach (['id', 'username', 'phone', 'email', 'email_verified_at', 'role_id', 'password', 'organizational_team_id', 'kelompok'] as $key) {
                $this->patchJson(self::URL, ['name' => 'Rejected', $key => $other->id])->assertUnprocessable();
            }
            $this->assertSame($user->name, $user->fresh()->name);
            $fields[1]['value'] = 'Nama Baru';
            $this->patchJson(self::URL, ['name' => 'Nama Baru'])->assertOk()->assertExactJson(['data' => ['fields' => $fields]]);
            $this->assertSame('Nama Baru', $user->fresh()->name);
            $this->assertSame($other->name, $other->fresh()->name);
        }
    }

    public function test_guru_mirrors_name_only_and_keeps_portal_restrictions(): void
    {
        $user = $this->staff(User::ROLE_GURU);
        $teacher = $user->teacherProfile()->create([
            'name' => 'Awal', 'whatsapp' => '081234567890', 'whatsapp_normalized' => '6281234567890',
            'kelompok' => 'Test', 'participation_role' => 'main', 'is_active' => true,
            'consented_at' => now(), 'submitted_at' => now(),
        ]);
        $this->loginAs($user, ['kbm:guru'])->getJson(self::URL)->assertOk();
        $this->patchJson(self::URL, ['whatsapp' => '081111111111'])->assertUnprocessable();
        $this->patchJson(self::URL, ['name' => 'Guru Baru'])->assertOk();
        $this->assertSame('Guru Baru', $user->fresh()->name);
        $this->assertSame('Guru Baru', $teacher->fresh()->name);
        $this->assertSame('6281234567890', $teacher->fresh()->whatsapp_normalized);
        $user->update(['must_change_password' => true]);
        $this->loginAs($user, ['kbm:guru'])->getJson(self::URL)->assertForbidden();
        $user->update(['must_change_password' => false]);
        $teacher->update(['is_active' => false]);
        $this->loginAs($user, ['*'])->patchJson(self::URL, ['name' => 'Blocked'])->assertForbidden();
    }

    public function test_family_profiles_are_disjoint_and_patch_preserves_omitted_values(): void
    {
        $student = Siswa::factory()->create(['ortu_username' => 'parent', 'phone' => null]);
        $fields = $this->loginAs($student, ['siswa', 'mobile-chat'])->getJson(self::URL)->assertOk()->json('data.fields');
        $this->assertSame(['nis', 'nama', 'phone', 'tempat_lahir', 'tanggal_lahir'], array_column($fields, 'key'));
        $this->assertSame(['key' => 'phone', 'label' => 'Nomor HP Generus', 'value' => null, 'editable' => true, 'max_length' => 20], $fields[2]);
        foreach (['nis', 'kelas_id', 'school_grade', 'tanggal_lahir', 'profile_assignment_confirmed_at', 'nama_wali', 'phone_wali', 'email_wali', 'ortu_password'] as $key) {
            $this->patchJson(self::URL, ['nama' => 'Blocked', $key => null])->assertUnprocessable();
        }
        $this->patchJson(self::URL, ['phone' => '081234567890', 'tempat_lahir' => 'Solo'])->assertOk()->assertJsonPath('data.fields.2.value', '081234567890');
        $fields = $this->loginAs($student, ['ortu'])->getJson(self::URL)->assertOk()->json('data.fields');
        $this->assertSame(['ortu_username', 'nama_wali', 'phone_wali', 'email_wali'], array_column($fields, 'key'));
        foreach (['nama', 'phone', 'nis', 'ortu_username', 'metadata'] as $key) {
            $this->patchJson(self::URL, ['nama_wali' => 'Blocked', $key => 'invalid'])->assertUnprocessable();
        }
        $this->patchJson(self::URL, ['email_wali' => 'invalid'])->assertUnprocessable();
        $this->patchJson(self::URL, ['email_wali' => 'parent@example.org'])->assertOk();
        $this->assertDatabaseHas('siswa', ['id' => $student->id, 'nama' => $student->nama, 'nama_wali' => $student->nama_wali,
            'phone' => '081234567890', 'tempat_lahir' => 'Solo', 'phone_wali' => $student->phone_wali, 'email_wali' => 'parent@example.org']);
    }

    public function test_invalid_tokens_and_malformed_changes_fail_closed(): void
    {
        $student = Siswa::factory()->create();
        foreach ([['*'], ['siswa', 'ortu'], ['mobile-chat'], ['kbm:guru', 'siswa']] as $abilities) {
            $this->loginAs($student, $abilities)->getJson(self::URL)->assertForbidden();
            $this->patchJson(self::URL, ['nama' => 'Blocked'])->assertForbidden();
        }
        $this->loginAs(Siswa::factory()->inactive()->create(), ['siswa'])->getJson(self::URL)->assertForbidden();
        $this->loginAs($this->staff(User::ROLE_ADMIN), ['ortu'])->getJson(self::URL)->assertForbidden();
        $this->loginAs($student, ['siswa']);
        foreach ([[], ['nama' => null], ['nama' => ['nested']], ['nama' => str_repeat('x', 101)], ['phone' => 'invalid']] as $payload) {
            $this->patchJson(self::URL, $payload)->assertUnprocessable();
        }
        $this->patchJson(self::URL.'?nama=Ignored', ['phone' => null])->assertUnprocessable();
        $this->assertSame($student->nama, $student->fresh()->nama);
    }
}
