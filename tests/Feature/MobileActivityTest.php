<?php

namespace Tests\Feature;

use App\Models\AttendanceSchedule;
use App\Models\PamongSiswa;
use App\Models\Role;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MobileActivityTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/kbm/activities';
    private const CALENDAR = '/api/v1/calendar/events?start=2027-01-01&end=2027-01-31';
    private const BODY = [
        'type' => 'pkg_monthly', 'title' => 'Pertemuan terbatas', 'location' => 'Aula',
        'date' => '2027-01-10', 'start_time' => '08:00', 'end_time' => '10:00',
        'grade' => 'smp_7', 'audiences' => ['ortu', 'pamong'],
    ];

    private function staff(string $role): User
    {
        $role = Role::firstOrCreate(['name' => $role], ['display_name' => $role, 'is_active' => true, 'permissions' => ['*']]);
        return User::factory()->create(['role_id' => $role->id, 'status' => 'active', 'must_change_password' => false]);
    }

    private function login(User|Siswa $owner, string $ability = '*'): void
    {
        app('auth')->forgetGuards();
        $this->withToken($owner->createToken('mobile', [$ability])->plainTextToken);
    }

    public function test_role_and_grade_filter_and_revision_conflict(): void
    {
        $admin = $this->staff(User::ROLE_ADMIN);
        $this->login($admin);
        $id = $this->postJson(self::API, self::BODY)->assertOk()->assertJsonPath('data.revision', 1)->json('data.id');
        $this->postJson(self::API, self::BODY)->assertConflict();
        $this->getJson(self::API.'?month=2027-01')->assertJsonCount(1, 'data.records');
        $this->getJson(self::CALENDAR)->assertOk()->assertDontSee('Pertemuan terbatas');
        $child = Siswa::factory()->create(['school_grade' => 'smp_7']);
        $this->login($child, 'siswa');
        $this->getJson(self::CALENDAR)->assertOk()->assertDontSee('Pertemuan terbatas');
        $this->login($child, 'ortu');
        $this->getJson(self::CALENDAR)->assertOk()->assertJsonPath('data.0.id', 'activity-'.$id)->assertDontSee('audiences');
        $this->getJson(self::API)->assertForbidden();
        $this->login(Siswa::factory()->create(['school_grade' => 'smp_8']), 'ortu');
        $this->getJson(self::CALENDAR.'&school_grade=smp_7&siswa_id='.$child->id)->assertOk()->assertDontSee('Pertemuan terbatas');
        $teacher = $this->staff(User::ROLE_TEACHER);
        $this->login($teacher);
        $this->postJson(self::API, self::BODY)->assertForbidden();
        $this->getJson(self::CALENDAR)->assertOk()->assertDontSee('Pertemuan terbatas');
        PamongSiswa::create(['pamong_id' => $teacher->id, 'siswa_id' => $child->id]);
        $this->getJson(self::CALENDAR)->assertOk()->assertSee('Pertemuan terbatas');
        $this->login($admin);
        $url = self::API.'/'.$id;
        $this->patchJson($url, ['revision' => 1, 'type' => 'extra_activity', 'audiences' => ['admin'], 'grade' => null] + self::BODY)
            ->assertOk()->assertJsonPath('data.revision', 2);
        $this->patchJson($url, ['revision' => 1, 'cancel' => true])->assertConflict();
        $this->getJson(self::CALENDAR)->assertOk()->assertJsonPath('data.0.type', 'extra_activity');
        $this->patchJson($url, ['revision' => 2, 'cancel' => true])->assertOk()->assertJsonPath('data.cancelled', true);
        $this->getJson(self::CALENDAR)->assertOk()->assertDontSee('Pertemuan terbatas');
        $this->assertDatabaseCount('kbm_activity_revisions', 3);
    }

    public function test_monthly_calendar_reuses_window_without_changing_attendance(): void
    {
        $window = AttendanceSchedule::create(['name' => 'Internal', 'start_date' => '2027-01-10', 'end_date' => '2027-01-10',
            'open_time' => '08:00', 'close_time' => '10:00', 'days' => ['sunday'], 'target_audience' => 'all', 'is_active' => true]);
        $this->login($this->staff(User::ROLE_ADMIN));
        $this->postJson(self::API, ['audiences' => ['siswa']] + self::BODY)->assertOk();
        $this->login(Siswa::factory()->create(['school_grade' => 'smp_7']), 'siswa');
        $this->getJson(self::CALENDAR)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Pertemuan terbatas');
        $this->assertTrue($window->fresh()->is_active);
    }
}
