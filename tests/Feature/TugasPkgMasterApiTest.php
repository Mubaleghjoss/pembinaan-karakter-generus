<?php

namespace Tests\Feature;

use App\Models\Karakter;
use App\Models\Role;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TugasPkgMasterApiTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/v1/admin/tugas-pkg/master';

    public function test_both_endpoints_require_an_active_admin_user(): void
    {
        $this->getJson(self::ENDPOINT)->assertUnauthorized();
        $this->postJson(self::ENDPOINT, $this->task())->assertUnauthorized();

        $role = Role::query()->create([
            'name' => User::ROLE_TEACHER,
            'display_name' => 'Pamong',
            'permissions' => ['*'],
            'is_active' => true,
        ]);
        $pamong = User::factory()->create(['role_id' => $role->id]);
        $inactiveAdmin = User::factory()->inactive()->create(['role_id' => $this->adminRole()->id]);
        $student = Siswa::factory()->create();

        foreach ([[$pamong, ['*']], [$inactiveAdmin, ['*']], [$student, ['siswa']], [$student, ['ortu']]] as [$actor, $abilities]) {
            Sanctum::actingAs($actor, $abilities);
            $this->getJson(self::ENDPOINT)->assertForbidden();
            $this->postJson(self::ENDPOINT, $this->task())->assertForbidden();
        }

        $this->assertDatabaseCount('karakter', 0);
    }

    public function test_admin_lists_master_rows_in_bounded_pages_without_deactivating_tasks(): void
    {
        Sanctum::actingAs($this->activeAdmin());
        $this->getJson(self::ENDPOINT)->assertOk()->assertExactJson([
            'data' => [],
            'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 0],
        ]);

        $expired = Karakter::query()->create($this->task([
            'nama' => 'B Tugas',
            'tanggal_selesai' => now()->subDay()->toDateString(),
        ]));
        Karakter::query()->create($this->task(['nama' => 'A Tugas', 'is_active' => false]));

        $this->getJson(self::ENDPOINT.'?per_page=1')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.is_active', false)
            ->assertJsonPath('data.0.nama', 'A Tugas');
        $this->getJson(self::ENDPOINT.'?per_page=1&page=2')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $expired->id)
            ->assertJsonPath('data.0.tanggal_selesai', $expired->tanggal_selesai->toDateString())
            ->assertJsonPath('meta', ['current_page' => 2, 'last_page' => 2, 'per_page' => 1, 'total' => 2]);
        $this->getJson(self::ENDPOINT.'?per_page=101&page=0')
            ->assertUnprocessable()->assertJsonValidationErrors(['per_page', 'page']);
        $this->assertTrue($expired->refresh()->is_active);
    }

    public function test_admin_creates_only_master_row_with_normalized_fields(): void
    {
        Sanctum::actingAs($this->activeAdmin());

        $response = $this->postJson(self::ENDPOINT, $this->task([
            'jenis_penyelesaian' => 'klik',
            'target_klik' => 8,
            'target_teks' => 'Tidak dipakai',
            'tanggal_mulai' => '2026-07-01',
            'tanggal_selesai' => '2026-07-31',
            'allows_photo_proof' => true,
            'photo_proof_bonus_points' => null,
            'photo_proof_instruction' => 'Foto hasil',
            'voice_note_bonus_points' => 8,
            'voice_note_instruction' => 'Tidak dipakai',
            'voice_note_max_seconds' => 30,
            'proof_requirement' => 'required_any',
            'is_active' => false,
        ]))->assertCreated();

        $response->assertExactJson(['data' => [
            'id' => $response->json('data.id'),
            'nama' => 'Baca Buku',
            'deskripsi' => null,
            'kategori' => 'harian',
            'tanggal_mulai' => '2026-07-01',
            'tanggal_selesai' => '2026-07-31',
            'poin' => 10,
            'is_active' => true,
            'jenis_penyelesaian' => 'klik',
            'target_teks' => null,
            'target_klik' => 8,
            'allows_photo_proof' => true,
            'photo_proof_bonus_points' => 0,
            'photo_proof_instruction' => 'Foto hasil',
            'allows_voice_note_proof' => false,
            'voice_note_bonus_points' => 0,
            'voice_note_instruction' => null,
            'proof_requirement' => 'required_any',
            'voice_note_max_seconds' => null,
        ]]);
        $this->assertDatabaseHas('karakter', ['id' => $response->json('data.id'), 'nama' => 'Baca Buku']);
        $this->assertDatabaseCount('siswa_karakter_checklist', 0);
        $this->assertDatabaseCount('point_transactions', 0);
    }

    public function test_web_redirect_is_preserved_and_api_applies_the_same_creation_rules(): void
    {
        $admin = $this->activeAdmin();
        $this->actingAs($admin, 'web')->post(route('tugas-pkg.store'), $this->task([
            'proof_requirement' => 'required_any',
            'target_klik' => 3,
        ]))->assertRedirect(route('tugas-pkg.master'));

        $this->assertDatabaseHas('karakter', [
            'nama' => 'Baca Buku',
            'proof_requirement' => 'optional',
            'target_klik' => null,
        ]);

        Sanctum::actingAs($admin);
        $this->postJson(self::ENDPOINT, $this->task([
            'kategori' => 'tahunan',
            'jenis_penyelesaian' => 'klik',
            'tanggal_mulai' => '2026-07-31',
            'tanggal_selesai' => '2026-07-01',
            'poin' => 1001,
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors(['nama', 'kategori', 'target_klik', 'tanggal_selesai', 'poin']);
        $this->assertDatabaseCount('karakter', 1);
    }

    private function activeAdmin(): User
    {
        return User::factory()->create([
            'role_id' => $this->adminRole()->id,
            'status' => 'active',
        ]);
    }

    private function adminRole(): Role
    {
        return Role::query()->firstOrCreate(['name' => User::ROLE_ADMIN], [
            'display_name' => 'Admin',
            'permissions' => ['*'],
            'is_active' => true,
        ]);
    }

    private function task(array $overrides = []): array
    {
        return array_replace([
            'nama' => 'Baca Buku',
            'kategori' => 'harian',
            'poin' => 10,
            'jenis_penyelesaian' => 'checklist',
        ], $overrides);
    }
}
