<?php

namespace Tests\Feature;

use App\Models\PamongSiswa;
use App\Models\Siswa;
use App\Models\User;
use App\Services\PamongAssignmentBoardService;
use App\Services\PamongAssignmentVersionConflict;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminBinaanPamongApiTest extends TestCase
{
    private const BASE = '/api/v1/admin/binaan-pamong';

    protected function setUp(): void
    {
        parent::setUp();

        // This suite never runs migrations or writes to a configured database on disk.
        self::assertTrue(app()->environment('testing'));
        $connection = DB::connection();
        self::assertSame('sqlite', $connection->getDriverName());
        self::assertSame(':memory:', $connection->getDatabaseName());

        (require database_path('migrations/2026_10_10_000001_create_binaan_history.php'))->up();
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('permissions')->nullable();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->constrained();
            $table->string('name');
            $table->string('username');
            $table->string('status');
        });
        Schema::create('siswa', function (Blueprint $table) {
            $table->id();
            $table->string('nama');
            $table->string('nis');
            $table->string('school_grade')->nullable();
            $table->string('status');
            $table->boolean('is_active');
        });
        Schema::create('pamong_siswa', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pamong_id')->constrained('users');
            $table->foreignId('siswa_id')->constrained('siswa');
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users');
            $table->unique(['pamong_id', 'siswa_id']);
        });
    }

    public function test_only_active_admin_can_access_the_editor(): void
    {
        $pamong = $this->staff(User::ROLE_TEACHER, 'Pamong');
        $roster = self::BASE.'/'.$pamong->id;
        $this->getJson(self::BASE.'/lookup/pamong')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHORIZED');
        $this->getJson($roster.'/lookup/siswa')->assertUnauthorized();
        $this->patchJson($roster.'/siswa')->assertUnauthorized();

        $student = $this->student('Siswa', 'sd_1');
        foreach ([[$pamong, ['*']], [$this->staff(User::ROLE_ADMIN, 'Inactive', 'inactive'), ['*']],
            [$this->staff(User::ROLE_GURU, 'Guru'), ['*']], [$student, ['siswa']], [$student, ['ortu']]] as [$actor, $abilities]) {
            Sanctum::actingAs($actor, $abilities);
            $this->getJson(self::BASE.'/lookup/pamong')->assertForbidden();
            $this->getJson($roster.'/lookup/siswa')->assertForbidden();
            $this->patchJson($roster.'/siswa')->assertForbidden()->assertJsonPath('code', 'HTTP_ERROR');
        }
    }

    public function test_lookups_return_eligible_empty_pamong_and_active_students_across_grades(): void
    {
        $admin = $this->staff(User::ROLE_ADMIN, 'Admin');
        $empty = $this->staff(User::ROLE_TEACHER, 'Alfa');
        $pamong = $this->staff(User::ROLE_TEACHER, 'Beta');
        $this->staff(User::ROLE_TEACHER, 'Gamma', 'inactive');
        $this->staff(User::ROLE_GURU, 'Guru');
        $a = $this->student('Peserta A', 'sd_1');
        $b = $this->student('Peserta B', 'smp_7');
        $this->student('Peserta C', 'sma_10', 'graduated');
        $this->student('Peserta D', 'sma_10', 'active', false);
        PamongSiswa::create(['pamong_id' => $pamong->id, 'siswa_id' => $b->id]);
        Sanctum::actingAs($admin);

        $this->getJson(self::BASE.'/lookup/pamong?per_page=1')->assertOk()->assertExactJson([
            'success' => true,
            'data' => [['pamong_id' => $empty->id, 'nama' => 'Alfa', 'username' => 'alfa', 'jumlah_binaan' => 0]],
            'meta' => ['current_page' => 1, 'last_page' => 2, 'per_page' => 1, 'total' => 2],
        ]);
        $this->getJson(self::BASE.'/lookup/pamong?search=Beta')->assertOk()
            ->assertJsonPath('data.0.jumlah_binaan', 1)->assertJsonPath('meta.total', 1);
        $this->getJson(self::BASE."/{$empty->id}/lookup/siswa")->assertOk()->assertJsonPath('data.1.is_assigned', false);
        $this->getJson(self::BASE."/{$pamong->id}/lookup/siswa")->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.school_grade', 'sd_1')->assertJsonPath('data.0.is_assigned', false)
            ->assertJsonPath('data.1.school_grade', 'smp_7')->assertJsonPath('data.1.is_assigned', true);
        $this->getJson(self::BASE."/{$pamong->id}/lookup/siswa?search={$a->nis}")->assertOk()
            ->assertJsonPath('data.0.id', $a->id)->assertJsonPath('meta.total', 1);
        $this->getJson(self::BASE.'/lookup/pamong?per_page=51')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    }

    public function test_explicit_pair_changes_are_idempotent_and_preserve_unrelated_rows(): void
    {
        $admin = $this->staff(User::ROLE_ADMIN, 'Admin');
        $pamong = $this->staff(User::ROLE_TEACHER, 'Alfa');
        $other = $this->staff(User::ROLE_TEACHER, 'Beta');
        $inactive = $this->staff(User::ROLE_TEACHER, 'Gamma', 'inactive');
        $student = $this->student('Visible', 'sd_1');
        $hidden = $this->student('Hidden', 'smp_7', 'inactive');
        $past = $this->student('Past', 'sma_10');
        $untouched = collect([
            ['pamong_id' => $other->id, 'siswa_id' => $past->id],
            ['pamong_id' => $inactive->id, 'siswa_id' => $hidden->id],
            ['pamong_id' => $pamong->id, 'siswa_id' => $hidden->id],
            ['pamong_id' => $pamong->id, 'siswa_id' => $past->id, 'ended_at' => now()->subDay(), 'ended_by' => $admin->id],
        ])->map(fn ($row) => PamongSiswa::create($row)->refresh()->getAttributes());
        Sanctum::actingAs($admin);

        $change = fn ($operation) => $this->patchJson(self::BASE."/{$pamong->id}/siswa", ['siswa_id' => $student->id, 'operation' => $operation]);
        $change('end')->assertOk()->assertJsonPath('data.changed', false);
        $change('add')->assertOk()->assertExactJson(['success' => true, 'data' => [
            'pamong_id' => $pamong->id, 'siswa_id' => $student->id, 'is_assigned' => true, 'changed' => true,
        ]]);
        $change('add')->assertOk()->assertJsonPath('data.changed', false);
        $this->patchJson(self::BASE."/{$pamong->id}/siswa", ['siswa_id' => $hidden->id, 'operation' => 'end'])
            ->assertUnprocessable()->assertJsonValidationErrors('siswa_id');
        $pair = PamongSiswa::where('pamong_id', $pamong->id)->where('siswa_id', $student->id)->firstOrFail();
        $this->getJson('/api/v1/binaan-pamong/'.$pamong->id.'/siswa?search=Visible')->assertOk()->assertJsonPath('data.0.id', $student->id);

        $change('end')->assertOk()->assertJsonPath('data.is_assigned', false)->assertJsonPath('data.changed', true);
        $ended = $pair->refresh()->getAttributes();
        $this->assertNotNull($ended['ended_at']);
        $this->assertSame($admin->id, $ended['ended_by']);
        $this->travel(1)->minute();
        $change('end')->assertOk()->assertJsonPath('data.changed', false);
        $this->assertSame($ended, $pair->refresh()->getAttributes());
        $this->getJson('/api/v1/binaan-pamong/'.$pamong->id.'/siswa?search=Visible')->assertOk()->assertJsonCount(0, 'data');

        $change('add')->assertOk()->assertJsonPath('data.changed', true);
        $this->assertNull($pair->refresh()->ended_at);
        $this->assertNull($pair->ended_by);
        $this->assertDatabaseHas('binaan_history', ['started_at' => $ended['created_at'], 'ended_at' => $ended['ended_at'], 'ended_by' => $admin->id]);
        $this->assertDatabaseCount('pamong_siswa', 5);
        foreach ($untouched as $original) {
            $this->assertSame($original, PamongSiswa::findOrFail($original['id'])->getAttributes());
        }
    }

    public function test_invalid_operations_and_ineligible_ids_do_not_write(): void
    {
        $admin = $this->staff(User::ROLE_ADMIN, 'Admin');
        $pamong = $this->staff(User::ROLE_TEACHER, 'Active');
        $inactive = $this->staff(User::ROLE_TEACHER, 'Inactive', 'inactive');
        $student = $this->student('Active', 'sd_1');
        $alumni = $this->student('Alumni', 'sma_10', 'graduated');
        Sanctum::actingAs($admin);

        $this->patchJson(self::BASE."/{$pamong->id}/siswa", ['siswa_id' => $student->id])
            ->assertUnprocessable()->assertJsonValidationErrors('operation');
        $this->patchJson(self::BASE."/{$pamong->id}/siswa", ['siswa_id' => $student->id, 'operation' => 'replace'])
            ->assertUnprocessable()->assertJsonValidationErrors('operation');
        foreach ([$admin->id, $inactive->id, 9999] as $invalidPamong) {
            $this->patchJson(self::BASE."/{$invalidPamong}/siswa", ['siswa_id' => $student->id, 'operation' => 'add'])
                ->assertUnprocessable()->assertJsonValidationErrors('pamong_id');
        }
        foreach ([$alumni->id, 9999] as $invalidStudent) {
            $this->patchJson(self::BASE."/{$pamong->id}/siswa", ['siswa_id' => $invalidStudent, 'operation' => 'add'])
                ->assertUnprocessable()->assertJsonValidationErrors('siswa_id');
        }
        $this->assertDatabaseCount('pamong_siswa', 0);
    }

    public function test_web_board_service_keeps_its_version_check_and_replacement_semantics(): void
    {
        $admin = $this->staff(User::ROLE_ADMIN, 'Admin');
        $first = $this->staff(User::ROLE_TEACHER, 'First');
        $second = $this->staff(User::ROLE_TEACHER, 'Second');
        $student = $this->student('Student', 'sd_1');
        $service = app(PamongAssignmentBoardService::class);
        $staleVersion = $service->version();
        $service->setPairActive($first->id, $student->id, true, $admin);
        $before = $service->version();
        $replacement = [['siswa_id' => $student->id, 'pamong_ids' => [$second->id], 'expected_pamong_ids' => [$first->id]]];

        try {
            $service->update($replacement, $admin, $staleVersion);
            $this->fail('Expected stale board update to be rejected');
        } catch (PamongAssignmentVersionConflict) {
            $this->assertSame($before, $service->version());
        }

        $result = $service->update($replacement, $admin, $before);
        $this->assertSame(1, $result['added']);
        $this->assertSame(1, $result['ended']);
        $this->assertSame([$second->id], PamongSiswa::active()->pluck('pamong_id')->all());
    }

    public function test_conflicts_require_confirmation_and_exact_current_owners(): void
    {
        $admin = $this->staff(User::ROLE_ADMIN, 'Admin');
        $a = $this->staff(User::ROLE_TEACHER, 'A');
        $b = $this->staff(User::ROLE_TEACHER, 'B');
        $student = $this->student('Student', 'sd_1');
        Sanctum::actingAs($admin);
        $url = self::BASE."/{$b->id}";
        PamongSiswa::create(['siswa_id' => $student->id, 'pamong_id' => $a->id]);
        $this->getJson($url.'/lookup/siswa?filter=other')->assertJsonPath('data.0.owners.0.id', $a->id);
        $this->getJson($url.'/lookup/siswa?filter=unassigned')->assertJsonCount(0, 'data');
        $this->patchJson($url.'/siswa', ['siswa_id' => $student->id, 'operation' => 'add'])->assertConflict();
        $move = ['operation' => 'move', 'siswa_id' => $student->id, 'expected_pamong_ids' => [$a->id]];
        $this->patchJson($url.'/siswa', $move)->assertUnprocessable();
        PamongSiswa::create(['siswa_id' => $student->id, 'pamong_id' => $b->id]);
        $this->getJson($url.'/lookup/siswa?filter=conflict')->assertJsonPath('data.0.conflict', true);
        $move['confirmed'] = true;
        $this->patchJson($url.'/siswa', $move)->assertConflict();
        $this->assertSame(2, PamongSiswa::active()->count());
        $move['expected_pamong_ids'][] = $b->id;
        $this->patchJson($url.'/siswa', $move)->assertOk();
        $this->assertSame([$b->id], PamongSiswa::active()->pluck('pamong_id')->all());
        $this->assertDatabaseHas('pamong_siswa', ['pamong_id' => $a->id, 'ended_by' => $admin->id]);
    }

    private function staff(string $role, string $name, string $status = 'active'): User
    {
        $roleId = DB::table('roles')->insertGetId(['name' => $role, 'permissions' => '["*"]']);
        $id = DB::table('users')->insertGetId(['role_id' => $roleId, 'name' => $name, 'username' => strtolower($name), 'status' => $status]);

        return User::findOrFail($id);
    }

    private function student(string $name, string $grade, string $status = 'active', bool $active = true): Siswa
    {
        $id = DB::table('siswa')->insertGetId(['nama' => $name, 'nis' => 'nis-'.DB::table('siswa')->count(),
            'school_grade' => $grade, 'status' => $status, 'is_active' => $active]);

        return Siswa::findOrFail($id);
    }
}
