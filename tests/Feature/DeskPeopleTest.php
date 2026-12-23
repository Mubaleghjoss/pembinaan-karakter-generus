<?php

namespace Tests\Feature;

use App\Models\KelompokBinaan;
use App\Models\Role;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class DeskPeopleTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role): User
    {
        $record = Role::firstOrCreate(['name'=>$role], ['display_name'=>$role,'is_active'=>true]);
        return User::factory()->create(['role_id'=>$record->id,'status'=>'active','password'=>Hash::make('Admin-test-12')]);
    }

    private function payload(): array
    {
        return [
            'nama'=>'Nadia Test', 'tanggal_lahir'=>'2012-03-07', 'nis'=>'NAD-100',
            'password'=>'Student-123', 'password_confirmation'=>'Student-123',
            'nama_wali'=>'Wali Nadia', 'phone_wali'=>'081234567891', 'ortu_username'=>'wali-nad',
            'ortu_password'=>'Guardian-456', 'ortu_password_confirmation'=>'Guardian-456',
            'kelompok'=>'pakulonan', 'school_grade'=>'smp_8', 'pamong_id'=>$this->staff(User::ROLE_TEACHER)->id,
        ];
    }

    public function test_only_admin_can_browse_and_filter_the_five_tabs(): void
    {
        $this->withoutVite();
        $this->actingAs($this->staff(User::ROLE_TEACHER))->getJson(route('desk.people'))->assertForbidden();
        $this->actingAs($this->staff(User::ROLE_ADMIN));
        $row = Siswa::factory()->create(['nama'=>'Nadia Test','nama_wali'=>'Wali Nadia','ortu_username'=>'wali-nad','kelompok'=>'pakulonan']);
        Siswa::factory()->create(['nama'=>'Salah Kelompok','kelompok'=>'sawah dalam 1','ortu_username'=>'wali-lain','nama_wali'=>'Wali Lain']);
        foreach (['generus','guru','pamong','ortu','admin'] as $type) {
            $this->get(route('desk.people', compact('type')))->assertOk()->assertSee('Direktori akun');
        }
        $this->get(route('desk.people', ['type'=>'ortu','q'=>'Wali','kelompok'=>'pakulonan','status'=>'active','profile'=>$row->id]))
            ->assertOk()->assertSee('Wali Nadia')->assertDontSee('Wali Lain')->assertSee('Kehadiran anak');
        $this->get(route('desk.people', ['create'=>'generus']))->assertOk()->assertSee('Login wali');
    }

    public function test_create_maps_one_student_and_rejects_duplicate_identity(): void
    {
        $this->actingAs($this->staff(User::ROLE_ADMIN));
        $data = $this->payload();
        $group = KelompokBinaan::create(['nama'=>'Tim A','pamong_id'=>$data['pamong_id']]);
        $data['kelompok_binaan_id'] = $group->id;
        $this->post(route('desk.people.store'), $data)->assertRedirect()->assertSessionHasNoErrors();
        $row = Siswa::where('nis', 'NAD-100')->sole();
        $this->assertSame('smp_8', $row->school_grade);
        $this->assertTrue(Hash::check('Student-123', $row->password));
        $this->assertTrue(Hash::check('Guardian-456', $row->ortu_password));
        $this->assertDatabaseHas('pamong_siswa', ['siswa_id'=>$row->id,'pamong_id'=>$data['pamong_id'],'ended_at'=>null]);
        $this->assertDatabaseHas('kelompok_binaan_anggota', ['siswa_id'=>$row->id,'kelompok_binaan_id'=>$group->id]);
        $this->post(route('desk.people.store'), ['nis'=>'nad-100'] + $data)->assertSessionHasErrorsIn('people', 'nis');
        $this->post(route('desk.people.store'), ['nis'=>'another','ortu_username'=>'another-parent'] + $data)->assertSessionHasErrorsIn('people', 'nama');
        $this->assertDatabaseCount('siswa', 1);
    }

    public function test_conflicting_owner_rolls_back_and_credentials_never_flash(): void
    {
        $this->actingAs($this->staff(User::ROLE_ADMIN));
        $data = $this->payload();
        $data['kelompok_binaan_id'] = KelompokBinaan::create(['nama'=>'Tim B','pamong_id'=>$this->staff(User::ROLE_TEACHER)->id])->id;
        $this->post(route('desk.people.store'), $data)->assertSessionHasErrorsIn('people', 'kelompok_binaan_id');
        $this->assertDatabaseMissing('siswa', ['nis'=>$data['nis']]);
        $this->assertDatabaseMissing('pamong_siswa', ['pamong_id'=>$data['pamong_id']]);
        $this->post(route('desk.people.store'), ['password_confirmation'=>'wrong'] + $data)->assertSessionHasErrorsIn('people', 'password');
        foreach (['Student-123','Guardian-456','wrong'] as $secret) {
            $this->assertStringNotContainsString($secret, serialize(session()->all()));
        }
    }

    public function test_edit_and_verified_password_are_scoped_to_guardian_and_audited(): void
    {
        $admin = $this->staff(User::ROLE_ADMIN);
        $this->actingAs($admin);
        $row = Siswa::factory()->create(['ortu_username'=>'wali-nad','nama'=>'Nadia Test']);
        $params = ['type'=>'ortu','id'=>$row->id,'q'=>'Nadia','page'=>2];
        $this->patch(route('desk.people.update',$params), ['name'=>'Wali Baru','current_username'=>'wali-nad','phone'=>'081234567890'])
            ->assertRedirect(route('desk.people',['type'=>'ortu','q'=>'Nadia','page'=>2,'profile'=>$row->id]));
        $this->assertSame('Wali Baru', $row->fresh()->nama_wali);
        $this->assertSame('Nadia Test', $row->fresh()->nama);
        $url = route('desk.people.password',$params);
        $data = ['current_username'=>'wali-nad','current_password'=>'Admin-test-12','password'=>'Change-456','password_confirmation'=>'Change-456'];
        $this->put($url, ['current_password'=>'wrong'] + $data)->assertSessionHasErrorsIn('people','current_password');
        $this->put($url, ['current_username'=>'stale'] + $data)->assertStatus(409);
        $this->assertSame($row->ortu_password, $row->fresh()->ortu_password);
        $this->put($url, $data)->assertRedirect();
        $this->assertTrue(Hash::check('Change-456',$row->fresh()->ortu_password));
        $this->assertSame($row->password, $row->fresh()->password);
        $this->assertDatabaseHas('pamong_activity_logs', ['user_id'=>$admin->id,'module'=>'accounts:ortu:'.$row->id,'action'=>'admin_account_password_reset']);
        $this->assertStringNotContainsString('Change-456', serialize(session()->all()));
    }
}
