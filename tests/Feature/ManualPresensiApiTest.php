<?php

namespace Tests\Feature;

use App\Models\AttendanceSchedule;
use App\Models\PamongPermission;
use App\Models\PamongSiswa;
use App\Models\Role;
use App\Models\Siswa;
use App\Models\User;
use App\Services\Contracts\QrTokenServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ManualPresensiApiTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/v1/presensi';

    private const PICKER = self::ENDPOINT.'/manual-students';

    private const SCHEDULE = self::ENDPOINT.'/active-schedule';

    private const BINAAN_MARKER = 'mobile:manual_attendance:create:binaan';

    private const ALL_STUDENTS_MARKER = 'mobile:manual_attendance:create:all_students';

    public function test_manual_entry_requires_active_staff_and_scanner_is_still_public(): void
    {
        $student = Siswa::factory()->create();
        $this->postJson(self::ENDPOINT, $this->attendance($student))->assertUnauthorized();
        $this->getJson(self::PICKER)->assertUnauthorized();
        $this->getJson(self::SCHEDULE)->assertUnauthorized();
        $this->postJson(self::ENDPOINT.'/scan-qr')->assertUnprocessable()->assertJsonValidationErrors('token');

        $admin = User::factory()->inactive()->create(['role_id' => $this->role(User::ROLE_ADMIN, ['*'])->id]);
        $guru = User::factory()->create(['role_id' => $this->role(User::ROLE_GURU, ['manage_attendance'])->id]);

        foreach ([[$student, ['siswa']], [$student, ['ortu']], [$admin, ['*']], [$guru, ['*']]] as [$actor, $abilities]) {
            Sanctum::actingAs($actor, $abilities);
            $this->postJson(self::ENDPOINT, $this->attendance($student))->assertForbidden();
            $this->getJson(self::PICKER)->assertForbidden();
            $this->getJson(self::SCHEDULE)->assertForbidden();
        }

        $this->assertDatabaseCount('presensi', 0);
    }

    public function test_public_scanner_can_still_record_a_valid_qr_without_staff_authentication(): void
    {
        $student = Siswa::factory()->create();
        $token = app(QrTokenServiceInterface::class)->generate($student);

        $this->postJson(self::ENDPOINT.'/scan-qr', ['student_id' => $student->id, 'token' => $token])
            ->assertOk()->assertJsonPath('data.siswa.id', $student->id)
            ->assertJsonPath('data.is_verified', false);
        $this->assertDatabaseHas('presensi', ['siswa_id' => $student->id, 'is_verified' => false]);
    }

    public function test_admin_can_record_any_active_student_and_inactive_students_are_rejected(): void
    {
        $admin = $this->activeAdmin();
        Sanctum::actingAs($admin);
        $active = Siswa::factory()->create(['status' => 'active', 'is_active' => true]);

        $this->postJson(self::ENDPOINT, $this->attendance($active, 'tidak_hadir'))
            ->assertCreated()->assertJsonPath('data.status', 'alpha')->assertJsonPath('data.is_verified', true);
        $this->assertDatabaseHas('presensi', ['siswa_id' => $active->id, 'verified_by' => $admin->id]);
        $this->postJson(self::ENDPOINT, $this->attendance($active))
            ->assertStatus(400)->assertJsonPath('code', 'DUPLICATE_ATTENDANCE');

        foreach ([['status' => 'inactive', 'is_active' => true], ['status' => 'active', 'is_active' => false]] as $attributes) {
            $inactive = Siswa::factory()->create($attributes);
            $this->postJson(self::ENDPOINT, $this->attendance($inactive))
                ->assertUnprocessable()->assertJsonValidationErrors('siswa_id');
        }

        $this->assertDatabaseCount('presensi', 1);
    }

    public function test_pamong_with_manual_create_can_only_record_current_binaan_by_default(): void
    {
        $pamong = $this->pamong([], ['manual_attendance'], ['create']);
        $assigned = Siswa::factory()->create();
        $former = Siswa::factory()->create();
        $unassigned = Siswa::factory()->create();
        PamongSiswa::query()->create(['pamong_id' => $pamong->id, 'siswa_id' => $assigned->id]);
        PamongSiswa::query()->create([
            'pamong_id' => $pamong->id,
            'siswa_id' => $former->id,
            'ended_at' => now()->subDay(),
        ]);

        Sanctum::actingAs($pamong);
        $this->postJson(self::ENDPOINT, $this->attendance($unassigned))->assertForbidden();
        $this->postJson(self::ENDPOINT, $this->attendance($former))->assertForbidden();
        $this->postJson(self::ENDPOINT, $this->attendance($assigned))->assertCreated();
        $this->assertDatabaseCount('presensi', 1);
        $this->assertDatabaseHas('presensi', ['siswa_id' => $assigned->id, 'verified_by' => $pamong->id]);
    }

    public function test_legacy_permission_does_not_replace_manual_menu_and_create_permissions(): void
    {
        $student = Siswa::factory()->create();

        foreach ([[[], ['create']], [['manual_attendance'], ['view']]] as [$menus, $operations]) {
            $pamong = $this->pamong(['manage_attendance'], $menus, $operations);
            PamongSiswa::query()->create(['pamong_id' => $pamong->id, 'siswa_id' => $student->id]);
            Sanctum::actingAs($pamong);
            $this->postJson(self::ENDPOINT, $this->attendance($student))->assertForbidden();
            $this->getJson(self::PICKER)->assertForbidden();
            $this->getJson(self::SCHEDULE)->assertForbidden();
        }

        $this->assertDatabaseCount('presensi', 0);
    }

    public function test_pamong_all_students_or_excluded_permission_allows_unassigned_active_student(): void
    {
        foreach ([[['manual_attendance'], ['create', 'all_students'], false], [[], [], true]] as [$menus, $operations, $excluded]) {
            $pamong = $this->pamong([], $menus, $operations, $excluded);
            $student = Siswa::factory()->create();
            Sanctum::actingAs($pamong);
            $this->getJson(self::PICKER.'?'.http_build_query(['search' => $student->nis]))
                ->assertOk()->assertJsonPath('data.0.id', $student->id);
            $this->postJson(self::ENDPOINT, $this->attendance($student))->assertCreated();
            $this->assertDatabaseHas('presensi', ['siswa_id' => $student->id, 'verified_by' => $pamong->id]);
        }
    }

    public function test_staff_login_and_me_derive_markers_instead_of_trusting_raw_permissions(): void
    {
        $pamong = $this->pamong([], ['manual_attendance'], ['create']);
        $pamong->role()->firstOrFail()->update(['permissions' => [
            'view_attendance', self::ALL_STUDENTS_MARKER, self::BINAAN_MARKER,
        ]]);

        $this->postJson('/api/v1/login', ['username' => $pamong->username, 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('user.role', User::ROLE_TEACHER)
            ->assertJsonPath('user.permissions', ['view_attendance', self::BINAAN_MARKER]);

        $pamong->pamongPermission()->firstOrFail()->update([
            'crud_permissions' => ['manual_attendance' => ['create', 'all_students']],
        ]);
        Sanctum::actingAs($pamong->fresh());
        $this->getJson('/api/v1/me')->assertOk()
            ->assertJsonPath('user.permissions', ['view_attendance', self::ALL_STUDENTS_MARKER]);

        $pamong->pamongPermission()->firstOrFail()->update([
            'menu_permissions' => [],
            'crud_permissions' => ['manual_attendance' => []],
            'is_excluded' => false,
        ]);
        Sanctum::actingAs($pamong->fresh());
        $this->getJson('/api/v1/me')->assertOk()
            ->assertJsonPath('user.permissions', ['view_attendance']);
    }

    public function test_picker_enforces_current_binaan_and_both_active_flags_when_searching(): void
    {
        $pamong = $this->pamong([], ['manual_attendance'], ['create']);
        $eligible = Siswa::factory()->create(['nama' => 'Target % Siswa']);
        $wrongStatus = Siswa::factory()->create(['nama' => 'Target Wrong Status', 'status' => 'inactive']);
        $inactive = Siswa::factory()->create(['nama' => 'Target Inactive', 'is_active' => false]);
        $former = Siswa::factory()->create(['nama' => 'Target Former']);
        $unassigned = Siswa::factory()->create(['nama' => 'Target Unassigned']);
        $ordinary = Siswa::factory()->create(['nama' => 'Target Ordinary']);

        foreach ([$eligible, $wrongStatus, $inactive, $ordinary, $former] as $student) {
            PamongSiswa::query()->create([
                'pamong_id' => $pamong->id,
                'siswa_id' => $student->id,
                'ended_at' => $student->is($former) ? now()->subDay() : null,
            ]);
        }

        Sanctum::actingAs($pamong);
        $this->getJson(self::PICKER.'?search=Target')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson(self::PICKER.'?search=%25')->assertOk()->assertExactJson([
            'data' => [['id' => $eligible->id, 'nama' => $eligible->nama, 'nis' => $eligible->nis]],
            'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 20, 'total' => 1],
        ]);
        $this->getJson(self::PICKER.'?search='.$eligible->nis)->assertOk()->assertJsonPath('data.0.id', $eligible->id);
        $this->getJson(self::PICKER.'?search='.$unassigned->nis)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_pkg_manager_uses_its_raw_role_name_and_same_manual_permissions(): void
    {
        $manager = $this->pamong([], ['manual_attendance'], ['create'], roleName: User::ROLE_PKG_MANAGER);
        Sanctum::actingAs($manager);

        $this->getJson('/api/v1/me')->assertOk()
            ->assertJsonPath('user.role', 'pkg_manager')
            ->assertJsonPath('user.permissions', [...$manager->getAllPermissions(), self::BINAAN_MARKER]);
        $this->getJson(self::PICKER)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_admin_picker_paginates_deterministically_and_rejects_unbounded_inputs(): void
    {
        Sanctum::actingAs($this->activeAdmin());
        $attributes = ['nama' => 'Same Name', 'status' => 'active', 'is_active' => true];
        Siswa::factory()->create($attributes);
        $second = Siswa::factory()->create($attributes);

        $this->getJson(self::PICKER.'?search=Same&page=2&per_page=1')->assertOk()->assertExactJson([
            'data' => [['id' => $second->id, 'nama' => $second->nama, 'nis' => $second->nis]],
            'meta' => ['current_page' => 2, 'last_page' => 2, 'per_page' => 1, 'total' => 2],
        ]);
        $this->getJson(self::PICKER.'?page=1000001&per_page=101&search[]=bad')->assertUnprocessable()
            ->assertJsonValidationErrors(['page', 'per_page', 'search']);
    }

    public function test_schedule_reports_local_time_and_rechecks_closing_time_on_submit(): void
    {
        $schedule = $this->morningSchedule();
        Sanctum::actingAs($this->activeAdmin());
        $response = $this->getJson(self::SCHEDULE)->assertOk()->assertExactJson(['data' => [
            'id' => $schedule->id,
            'name' => 'Pagi',
            'target_audience' => 'siswa',
            'tanggal' => '2026-03-04',
            'server_time' => '07:12',
            'open_time' => '07:00',
            'close_time' => '08:00',
            'is_open' => true,
        ]]);
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $entry = $this->attendance(Siswa::factory()->create(), 'hadir') + ['jam_masuk' => '07:12'];
        $this->travelTo(now()->setTime(8, 0, 1));
        $this->getJson(self::SCHEDULE)->assertOk()->assertJsonPath('data.is_open', false);
        $this->postJson(self::ENDPOINT, $entry + ['attendance_schedule_id' => $schedule->id])
            ->assertUnprocessable()->assertJsonValidationErrors('attendance_schedule_id');
        $this->assertDatabaseCount('presensi', 0);
        $this->postJson(self::ENDPOINT, $entry)->assertCreated();
    }

    public function test_schedule_rejects_stale_id_date_and_inapplicable_schedules(): void
    {
        $schedule = $this->morningSchedule();
        Sanctum::actingAs($this->activeAdmin());
        $entry = $this->attendance(Siswa::factory()->create()) + ['attendance_schedule_id' => $schedule->id];
        foreach ([null, 'bad', $schedule->id + 1] as $id) {
            $this->postJson(self::ENDPOINT, ['attendance_schedule_id' => $id] + $entry)
                ->assertUnprocessable()->assertJsonValidationErrors('attendance_schedule_id');
        }
        $this->postJson(self::ENDPOINT, ['tanggal' => '2026-03-03'] + $entry)
            ->assertUnprocessable()->assertJsonValidationErrors('attendance_schedule_id');

        foreach ([['days' => ['monday']], ['target_audience' => 'pamong'], ['start_date' => '2026-03-05'], ['is_active' => false]] as $change) {
            $original = $schedule->only(array_keys($change));
            $schedule->update($change);
            $this->getJson(self::SCHEDULE)->assertOk()->assertExactJson(['data' => null]);
            $this->postJson(self::ENDPOINT, $entry)->assertUnprocessable()->assertJsonValidationErrors('attendance_schedule_id');
            $schedule->update($original);
        }
        $this->assertDatabaseCount('presensi', 0);
    }

    public function test_all_schedule_preserves_teacher_student_scope_and_duplicate_checks(): void
    {
        $schedule = $this->morningSchedule();
        $schedule->update(['target_audience' => 'all']);
        $teacher = $this->pamong([], ['manual_attendance'], ['create']);
        Sanctum::actingAs($teacher);
        $this->getJson(self::SCHEDULE)->assertOk()->assertJsonPath('data.target_audience', 'all');
        $student = Siswa::factory()->create();
        $entry = $this->attendance($student, 'hadir') + ['attendance_schedule_id' => $schedule->id];
        $this->postJson(self::ENDPOINT, $entry)->assertForbidden();
        PamongSiswa::query()->create(['pamong_id' => $teacher->id, 'siswa_id' => $student->id]);
        $student->update(['is_active' => false]);
        $this->postJson(self::ENDPOINT, $entry)->assertUnprocessable()->assertJsonValidationErrors('siswa_id');
        $student->update(['is_active' => true]);
        $this->postJson(self::ENDPOINT, $entry)->assertCreated()->assertJsonPath('data.is_verified', true);
        $this->postJson(self::ENDPOINT, $entry)->assertStatus(400)->assertJsonPath('code', 'DUPLICATE_ATTENDANCE');
        $this->assertDatabaseCount('presensi', 1);
    }

    private function morningSchedule(): AttendanceSchedule
    {
        $this->travelTo(now()->setDate(2026, 3, 4)->setTime(7, 12));
        AttendanceSchedule::query()->update(['is_active' => false]);

        return AttendanceSchedule::query()->create([
            'name' => 'Pagi', 'target_audience' => 'siswa', 'days' => ['wednesday'],
            'open_time' => '07:00:00', 'late_threshold' => '07:30:00', 'close_time' => '08:00:00',
            'is_active' => true,
        ]);
    }

    private function activeAdmin(): User
    {
        return User::factory()->create([
            'role_id' => $this->role(User::ROLE_ADMIN, ['*'])->id,
            'status' => 'active',
        ]);
    }

    private function attendance(Siswa $student, string $status = 'izin'): array
    {
        return ['siswa_id' => $student->id, 'tanggal' => now()->toDateString(), 'status' => $status];
    }

    private function pamong(
        array $permissions,
        array $menus,
        array $operations,
        bool $excluded = false,
        string $roleName = User::ROLE_TEACHER,
    ): User {
        $pamong = User::factory()->create(['role_id' => $this->role($roleName, $permissions)->id]);
        PamongPermission::query()->create([
            'user_id' => $pamong->id,
            'menu_permissions' => $menus,
            'crud_permissions' => ['manual_attendance' => $operations],
            'is_excluded' => $excluded,
        ]);

        return $pamong;
    }

    private function role(string $name, array $permissions): Role
    {
        return Role::query()->firstOrCreate(['name' => $name], [
            'display_name' => ucfirst($name),
            'permissions' => $permissions,
            'is_active' => true,
        ]);
    }
}
