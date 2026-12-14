<?php

namespace Tests\Feature;

use App\Models\Karakter;
use App\Models\PamongSiswa;
use App\Models\Presensi;
use App\Models\Role;
use App\Models\Siswa;
use App\Models\SiswaKarakterChecklist;
use App\Models\User;
use App\Services\TaskPwaNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class KelompokBinaanApiTest extends TestCase
{
    use RefreshDatabase;

    private const GROUPS = '/api/v1/admin/kelompok-binaan';
    private const REVIEW = '/api/v1/pamong/verifikasi';

    public function test_management_and_review_require_the_correct_active_role(): void
    {
        $this->getJson(self::GROUPS)->assertUnauthorized();
        $this->getJson(self::REVIEW)->assertUnauthorized();

        $pamong = $this->staff(User::ROLE_TEACHER);
        foreach ([$pamong, $this->staff(User::ROLE_PKG_MANAGER), $this->staff(User::ROLE_GURU),
            $this->staff(User::ROLE_ADMIN, 'inactive'), Siswa::factory()->create()] as $actor) {
            Sanctum::actingAs($actor);
            $this->getJson(self::GROUPS)->assertForbidden();
            $this->getJson(self::GROUPS.'/lookup/pamong')->assertForbidden();
            $this->getJson(self::GROUPS.'/lookup/siswa')->assertForbidden();
            $this->postJson(self::GROUPS, ['nama' => 'Binaan', 'pamong_id' => $pamong->id])->assertForbidden();
            $this->patchJson(self::GROUPS.'/1', ['nama' => 'New'])->assertForbidden();
            $this->postJson(self::GROUPS.'/1/archive')->assertForbidden();
            $this->putJson(self::GROUPS.'/1/anggota', ['siswa_id' => 1])->assertForbidden();
            $this->deleteJson(self::GROUPS.'/1/anggota/1')->assertForbidden();
            if ($actor !== $pamong) {
                $this->getJson(self::REVIEW)->assertForbidden();
                $this->postJson(self::REVIEW.'/bulk', ['ids' => [1]])->assertForbidden();
            }
        }
    }

    public function test_admin_can_paginate_lookup_edit_archive_and_reassign_cross_class_members(): void
    {
        $admin = $this->staff(User::ROLE_ADMIN);
        $firstPamong = $this->staff(User::ROLE_TEACHER);
        $secondPamong = $this->staff(User::ROLE_TEACHER);
        $inactive = $this->staff(User::ROLE_TEACHER, 'inactive');
        $a = Siswa::factory()->create(['nama' => 'Peserta A', 'school_grade' => 'sd_1']);
        $b = Siswa::factory()->create(['nama' => 'Peserta B', 'school_grade' => 'smp_7']);
        $ineligible = Siswa::factory()->create(['status' => 'inactive', 'is_active' => false]);
        Sanctum::actingAs($admin);

        $this->getJson(self::GROUPS.'/lookup/pamong?per_page=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 2);
        $this->postJson(self::GROUPS, ['nama' => 'Invalid', 'pamong_id' => $inactive->id])->assertUnprocessable()->assertJsonValidationErrors('pamong_id');
        $this->postJson(self::GROUPS, ['nama' => 'Invalid', 'pamong_id' => $admin->id])->assertUnprocessable();
        $group = $this->group($firstPamong, 'Alfa');
        $other = $this->group($secondPamong, 'Beta');
        $this->getJson(self::GROUPS.'?q=Alf&per_page=1')->assertOk()->assertJsonPath('data.0.id', $group)->assertJsonPath('meta.total', 1);
        $this->assign($group, $a);
        $this->assign($group, $b);
        $this->assign($group, $b);
        $editor = '/api/v1/admin/binaan-pamong/'.$secondPamong->id;
        $this->patchJson($editor.'/siswa', ['operation' => 'add', 'siswa_id' => $b->id])->assertUnprocessable();
        PamongSiswa::create(['siswa_id' => $b->id, 'pamong_id' => $secondPamong->id]);
        $this->getJson($editor.'/lookup/siswa?filter=conflict')->assertOk()->assertJsonPath('data.0.conflict', true)
            ->assertJsonPath('data.0.group_owner.id', $firstPamong->id);
        $this->putJson(self::GROUPS."/$group/anggota", ['siswa_id' => $ineligible->id])->assertUnprocessable();
        $this->getJson(self::GROUPS."/$group/anggota?per_page=1")->assertOk()->assertJsonPath('data.0.id', $a->id)->assertJsonPath('meta.total', 2);
        $this->getJson(self::GROUPS.'/lookup/siswa?q=Peserta%20A')->assertOk()->assertJsonPath('data.0.kelompok_binaan_id', $group);
        $this->patchJson(self::GROUPS."/$group", ['nama' => 'Alfa baru', 'pamong_id' => $secondPamong->id])
            ->assertConflict();
        $this->putJson(self::GROUPS."/$other/anggota", ['siswa_id' => $a->id])->assertConflict();

        $this->postJson(self::GROUPS."/$group/archive")->assertOk()->assertJsonPath('data.anggota_count', 2);
        $this->getJson(self::GROUPS.'?status=archived')->assertOk()->assertJsonPath('data.0.id', $group);
        $this->getJson(self::GROUPS)->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson(self::GROUPS.'/lookup/siswa?q=Peserta%20A')->assertOk()->assertJsonPath('data.0.kelompok_binaan_id', null);
        $this->patchJson(self::GROUPS."/$group", ['nama' => 'Invalid'])->assertConflict();
        $this->putJson(self::GROUPS."/$group/anggota", ['siswa_id' => $a->id])->assertConflict();
        $this->assign($other, $a);
        $this->assertDatabaseCount('kelompok_binaan_anggota', 2);
        $this->assertDatabaseHas('kelompok_binaan_anggota', ['siswa_id' => $a->id, 'kelompok_binaan_id' => $other]);
        $this->deleteJson(self::GROUPS."/$other/anggota/{$a->id}")->assertOk();
        $this->assertDatabaseMissing('kelompok_binaan_anggota', ['siswa_id' => $a->id]);
    }

    public function test_review_moves_pending_scope_without_reassigning_history_or_legacy_attendance_links(): void
    {
        $admin = $this->staff(User::ROLE_ADMIN);
        $first = $this->staff(User::ROLE_TEACHER);
        $second = $this->staff(User::ROLE_TEACHER);
        $a = Siswa::factory()->create();
        $outside = Siswa::factory()->create();
        PamongSiswa::query()->create(['siswa_id' => $a->id, 'pamong_id' => $first->id]);
        PamongSiswa::query()->create(['siswa_id' => $outside->id, 'pamong_id' => $second->id]);
        $attendance = Presensi::factory()->create(['siswa_id' => $a->id, 'is_verified' => true,
            'verified_by' => $first->id, 'verified_at' => now()]);
        $attendanceBefore = $attendance->fresh()->getRawOriginal();
        $historical = $this->checklist($a, $first);
        $pending = $this->checklist($a);
        $foreign = $this->checklist($outside);
        Sanctum::actingAs($first);
        $this->getJson(self::REVIEW.'?status=all')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.menunggu', 0);

        Sanctum::actingAs($admin);
        $group = $this->group($first, 'Alfa');
        $other = $this->group($second, 'Beta');
        $this->assign($group, $a);
        Sanctum::actingAs($first);
        $this->getJson(self::REVIEW)->assertOk()->assertJsonPath('data.0.id', $pending->id)->assertJsonPath('meta.menunggu', 1);

        Sanctum::actingAs($admin);
        $move = ['siswa_id' => $a->id, 'expected_group_id' => $group, 'target_pamong_id' => $second->id, 'confirmed' => true];
        $this->putJson(self::GROUPS."/$other/anggota", $move)->assertConflict();
        app(\App\Services\PamongAssignmentBoardService::class)->setPairActive($first->id, $a->id, false, $admin);
        $this->putJson(self::GROUPS."/$other/anggota", $move)->assertOk();
        $this->deleteJson(self::GROUPS."/$group/anggota/{$a->id}")->assertOk();
        Sanctum::actingAs($first);
        $this->getJson(self::REVIEW.'?status=all')->assertOk()->assertJsonPath('meta.total', 0);
        $this->postJson(self::REVIEW.'/'.$pending->id)->assertForbidden()->assertJsonPath('code', 'SISWA_NOT_ASSIGNED');
        $this->deleteJson(self::REVIEW.'/'.$historical->id, ['reason' => 'Sudah dipindahkan'])->assertForbidden();

        Sanctum::actingAs($second);
        $this->getJson(self::REVIEW.'?status=verified')->assertOk()->assertJsonPath('data.0.verified_by', $first->name);
        $this->deleteJson(self::REVIEW.'/'.$historical->id, ['reason' => 'Bukan verifikasi saya'])->assertForbidden()->assertJsonPath('code', 'HISTORICAL_VERIFICATION');
        $this->postJson(self::REVIEW.'/'.$historical->id)->assertConflict();
        $this->postJson(self::REVIEW.'/bulk', ['ids' => [$pending->id, $foreign->id, $pending->id, 100000]])
            ->assertOk()->assertJsonCount(1, 'data.berhasil')->assertJsonCount(2, 'data.gagal')->assertJsonPath('data.berhasil.0.id', $pending->id);
        $this->postJson(self::REVIEW.'/'.$pending->id)->assertConflict();
        $this->assertDatabaseHas('siswa_karakter_checklist', ['id' => $historical->id, 'verified_by' => $first->id, 'notes' => 'Catatan lama']);
        $this->assertDatabaseHas('siswa_karakter_checklist', ['id' => $pending->id, 'verified_by' => $second->id]);
        $this->assertDatabaseHas('siswa_karakter_checklist', ['id' => $foreign->id, 'verified_by' => null]);
        $this->assertFalse($first->isAssignedTo($a));
        $this->assertFalse($second->isAssignedTo($a));
        $this->assertDatabaseCount('pamong_siswa', 2);
        $this->assertSame($attendanceBefore, $attendance->fresh()->getRawOriginal());

        Sanctum::actingAs($admin);
        $this->postJson(self::GROUPS."/$other/archive")->assertOk();
        $this->postJson(self::REVIEW.'/'.$foreign->id)->assertOk();
        Sanctum::actingAs($second);
        $this->getJson(self::REVIEW.'?status=all')->assertOk()->assertJsonPath('meta.total', 0);
        $this->deleteJson(self::REVIEW.'/'.$pending->id, ['reason' => 'Kelompok diarsipkan'])->assertForbidden();
        $this->assertSame(0, app(TaskPwaNotificationService::class)->pendingVerificationCount($second));
    }

    public function test_web_direct_routes_and_bulk_work_share_the_review_scope(): void
    {
        $admin = $this->staff(User::ROLE_ADMIN);
        $first = $this->staff(User::ROLE_TEACHER);
        $second = $this->staff(User::ROLE_TEACHER);
        $student = Siswa::factory()->create();
        $historical = $this->checklist($student, $first);
        $pending = $this->checklist($student);
        Sanctum::actingAs($admin);
        $this->assign($this->group($second, 'Kelompok'), $student);

        $this->actingAs($first, 'web');
        $this->get(route('tugas-pkg.verification'))->assertOk()->assertViewHas('stats', ['total' => 0, 'verified' => 0, 'unverified' => 0]);
        $this->get(route('tugas-pkg.detail-siswa', ['siswa_id' => $student->id]))->assertForbidden();
        $this->put(route('tugas-pkg.verification.verify', $pending))->assertForbidden();
        $this->assertNull($pending->fresh()->verified_by);

        $this->actingAs($second, 'web');
        $this->get(route('tugas-pkg.verification'))->assertOk()->assertViewHas('stats', ['total' => 2, 'verified' => 1, 'unverified' => 1]);
        $this->put(route('karakter.verification.unverify', $historical), ['reason' => 'Data historis'])->assertForbidden();
        $this->delete(route('tugas-pkg.verification.destroy', $historical), ['reason' => 'Data historis'])->assertForbidden();
        $this->post(route('tugas-pkg.verification.bulk-action'), ['action' => 'verify', 'ids' => [$pending->id, $historical->id]])->assertRedirect();
        $this->assertEquals($second->id, $pending->fresh()->verified_by);
        $this->assertEquals($first->id, $historical->fresh()->verified_by);
    }

    private function staff(string $role, string $status = 'active'): User
    {
        $roleModel = Role::query()->firstOrCreate(['name' => $role], ['display_name' => $role, 'permissions' => ['*'], 'is_active' => true]);

        return User::factory()->create(['role_id' => $roleModel->id, 'status' => $status]);
    }

    private function group(User $pamong, string $name): int
    {
        return $this->postJson(self::GROUPS, ['nama' => $name, 'pamong_id' => $pamong->id])->assertCreated()->json('data.id');
    }

    private function assign(int $group, Siswa $student): void
    {
        $this->putJson(self::GROUPS."/$group/anggota", ['siswa_id' => $student->id])->assertOk();
    }

    private function checklist(Siswa $student, ?User $verifier = null): SiswaKarakterChecklist
    {
        $task = Karakter::query()->create(['nama' => 'Tugas '.(Karakter::query()->count() + 1), 'kategori' => 'harian', 'poin' => 10, 'is_active' => true]);

        return SiswaKarakterChecklist::create(['siswa_id' => $student->id, 'karakter_id' => $task->id,
            'checked_at' => now(), 'verified_at' => $verifier ? now() : null, 'verified_by' => $verifier?->id,
            'notes' => $verifier ? 'Catatan lama' : null]);
    }
}
