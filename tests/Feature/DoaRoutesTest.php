<?php

namespace Tests\Feature;

use App\Models\Doa;
use App\Models\Role;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DoaRoutesTest extends TestCase
{
    use RefreshDatabase { refreshTestDatabase as private performRefreshTestDatabase; }

    protected function refreshTestDatabase()
    {
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Doa route tests require in-memory SQLite.');
        }
        $this->performRefreshTestDatabase();
    }

    public function test_guest_is_redirected_to_login_or_unauthorized(): void
    {
        $this->getJson('/api/v1/doa')->assertUnauthorized();
        $this->postJson('/api/v1/doa', $this->payload())->assertUnauthorized();
        $this->get('/admin/doa')->assertRedirect(route('login'));
        $this->post('/admin/doa', $this->payload())->assertRedirect(route('login'));
    }

    public function test_admin_can_crud_through_api(): void
    {
        Sanctum::actingAs($this->admin());
        $id = $this->postJson('/api/v1/doa', $this->payload())->assertCreated()->json('data.id');
        $this->getJson('/api/v1/doa')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson('/api/v1/doa/'.$id)->assertOk()->assertJsonPath('data.judul', 'Doa makan');
        $this->putJson('/api/v1/doa/'.$id, $this->payload(['judul' => 'Doa tidur']))->assertOk()->assertJsonPath('data.judul', 'Doa tidur');
        $this->assertDatabaseHas('doas', ['id' => $id, 'judul' => 'Doa tidur']);
        $this->deleteJson('/api/v1/doa/'.$id)->assertNoContent();
        $this->assertDatabaseMissing('doas', ['id' => $id]);
    }

    public function test_admin_can_crud_through_web_routes(): void
    {
        $this->actingAs($this->admin());
        $this->get('/admin/doa')->assertOk();
        $this->get('/admin/doa/create')->assertOk();
        $this->post('/admin/doa', $this->payload())->assertRedirect('/admin/doa');
        $id = Doa::query()->firstOrFail()->id;
        $this->get('/admin/doa/'.$id)->assertOk();
        $this->get('/admin/doa/'.$id.'/edit')->assertOk();
        $this->put('/admin/doa/'.$id, $this->payload(['judul' => 'Doa tidur']))->assertRedirect('/admin/doa');
        $this->assertDatabaseHas('doas', ['id' => $id, 'judul' => 'Doa tidur']);
        $this->delete('/admin/doa/'.$id)->assertRedirect('/admin/doa');
        $this->assertDatabaseMissing('doas', ['id' => $id]);
    }

    public function test_student_can_read_but_cannot_write_api(): void
    {
        $doa = Doa::create($this->payload());
        Sanctum::actingAs(Siswa::factory()->create(), ['siswa']);
        $this->getJson('/api/v1/doa')->assertOk()->assertJsonPath('data.0.id', $doa->id);
        $this->getJson('/api/v1/doa/'.$doa->id)->assertOk()->assertJsonPath('data.judul', 'Doa makan');
        $this->postJson('/api/v1/doa', $this->payload())->assertForbidden();
        $this->putJson('/api/v1/doa/'.$doa->id, $this->payload(['judul' => 'Changed']))->assertForbidden();
        $this->deleteJson('/api/v1/doa/'.$doa->id)->assertForbidden();
        $this->assertDatabaseCount('doas', 1);
        $this->assertDatabaseHas('doas', ['id' => $doa->id, 'judul' => 'Doa makan']);
    }

    public function test_nonadmin_user_cannot_write_on_either_route(): void
    {
        $role = Role::query()->create(['name' => User::ROLE_TEACHER, 'display_name' => 'Pamong', 'permissions' => ['*'], 'is_active' => true]);
        $user = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        $doa = Doa::create($this->payload());
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/doa', $this->payload())->assertForbidden();
        $this->putJson('/api/v1/doa/'.$doa->id, $this->payload())->assertForbidden();
        $this->deleteJson('/api/v1/doa/'.$doa->id)->assertForbidden();
        $this->actingAs($user, 'web');
        $this->post('/admin/doa', $this->payload())->assertRedirect(route('dashboard'));
        $this->put('/admin/doa/'.$doa->id, $this->payload())->assertRedirect(route('dashboard'));
        $this->delete('/admin/doa/'.$doa->id)->assertRedirect(route('dashboard'));
        $this->assertDatabaseCount('doas', 1);
    }

    private function admin(): User
    {
        $role = Role::query()->firstOrCreate(['name' => User::ROLE_ADMIN], ['display_name' => 'Admin', 'permissions' => ['*'], 'is_active' => true]);
        return User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }

    private function payload(array $overrides = []): array
    {
        return array_replace(['judul' => 'Doa makan', 'arab' => 'بسم الله', 'latin' => 'Bismillah', 'arti' => 'Dengan nama Allah'], $overrides);
    }
}
