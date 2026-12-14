<?php

namespace Tests\Feature;

use App\Models\Materi;
use App\Models\MateriFolder;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MateriGroupIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, string $status = 'active'): User
    {
        $role = Role::firstOrCreate(['name' => $role], ['display_name' => $role, 'permissions' => ['*'], 'is_active' => true]);
        return User::factory()->create(['role_id' => $role->id, 'status' => $status]);
    }

    private function folder(string $name, ?int $parent = null): MateriFolder
    {
        return MateriFolder::firstOrCreate(['name' => $name, 'parent_id' => $parent], ['sort_order' => 0, 'is_active' => true]);
    }

    public function test_group_filters_include_descendants_and_do_not_leak_other_categories(): void
    {
        Sanctum::actingAs($this->user(User::ROLE_ADMIN));
        $pkg = $this->folder('PKG');
        $ppg = $this->folder('PPG');
        $pkgChild = $this->folder('pkg child', $pkg->id);
        $ppgChild = $this->folder('ppg child', $ppg->id);
        $deep = $this->folder('ppg deep', $ppgChild->id);
        foreach ([['pkg item', $pkgChild->id], ['ppg item', $deep->id], ['unfiled item', null]] as [$name, $id]) {
            Materi::create(['judul' => $name, 'materi_folder_id' => $id, 'is_active' => true]);
        }
        $this->getJson('/api/v1/materi?group=PKG')->assertOk()->assertSee('pkg item')->assertSee('unfiled item')->assertDontSee('ppg item');
        $this->getJson('/api/v1/materi?group=PPG')->assertOk()->assertSee('ppg item')->assertDontSee('pkg item')->assertDontSee('unfiled item');
        $this->getJson('/api/v1/materi?group=PKG&folder_id='.$deep->id)->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/materi/folders?group=PPG')->assertOk()->assertSee('ppg deep')->assertDontSee('pkg child');
        $this->getJson('/api/v1/materi?group=OTHER')->assertUnprocessable();
    }

    public function test_legacy_reads_are_explicit_and_classification_stays_pending(): void
    {
        $name = '2026_07_01_000000_classify_materi_folder_roots';
        $this->assertDatabaseMissing('migrations', ['migration' => $name]);
        $legacy = $this->folder('PPG');
        $legacy->update(['name' => 'MATERI PPG']);
        $extra = $this->folder('Separate root');
        $pkg = $this->folder('PKG');
        foreach ([['old lesson', $legacy, true], ['extra lesson', $extra, true], ['canonical lesson', $pkg, true], ['draft lesson', $extra, false]] as [$title, $folder, $active]) {
            Materi::create(['judul' => $title, 'materi_folder_id' => $folder->id, 'is_active' => $active]);
        }
        $snapshot = fn () => [MateriFolder::orderBy('id')->get()->toArray(), Materi::orderBy('id')->get()->toArray()];
        $before = $snapshot();
        $path = database_path("migrations/$name.php");
        if (is_file($path)) {
            $migration = require $path;
            $this->assertFalse($migration->shouldRun());
            try {
                $migration->up();
                $this->fail('Direct classification should be blocked');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('disabled', $e->getMessage());
            }
        }
        Sanctum::actingAs($this->user(User::ROLE_ADMIN));
        foreach (['/api/v1/materi', '/api/v1/admin/materi'] as $url) {
            $this->getJson($url)->assertOk()->assertSee('old lesson')->assertSee('extra lesson');
            $this->getJson($url.'/folders')->assertOk()->assertSee('MATERI PPG')->assertSee('Separate root');
            $this->getJson($url.'?group=PPG')->assertOk()->assertJsonCount(0, 'data');
            $this->getJson($url.'/folders?group=PPG')->assertOk()->assertJsonCount(0, 'data');
            $this->getJson($url.'?group=PKG')->assertOk()->assertSee('canonical lesson')->assertDontSee('old lesson')->assertDontSee('extra lesson');
            $this->getJson($url.'?group=PKG&folder_id='.$extra->id)->assertOk()->assertJsonCount(0, 'data');
            $this->getJson($url.'?group=ALL')->assertUnprocessable();
        }
        $this->getJson('/api/v1/admin/materi')->assertOk()->assertSee('draft lesson');
        Sanctum::actingAs($this->user(User::ROLE_TEACHER));
        $this->getJson('/api/v1/materi')->assertOk()->assertSee('old lesson')->assertDontSee('draft lesson');
        $this->getJson('/api/v1/admin/materi')->assertForbidden();
        $this->assertSame($before, $snapshot());
    }

    public function test_folder_moves_stay_within_category_and_cannot_create_cycles(): void
    {
        Sanctum::actingAs($this->user(User::ROLE_ADMIN));
        $pkg = $this->folder('PKG');
        $ppg = $this->folder('PPG');
        $a = $this->folder('a', $pkg->id);
        $b = $this->folder('b', $a->id);
        $sibling = $this->folder('sibling', $pkg->id);
        $url = '/api/v1/admin/materi/folders/';
        $this->putJson($url.$a->id, ['parent_id' => $ppg->id])->assertUnprocessable();
        $this->putJson($url.$a->id, ['parent_id' => $b->id])->assertUnprocessable();
        $this->putJson($url.$pkg->id, ['parent_id' => $ppg->id])->assertUnprocessable();
        $this->assertDatabaseHas('materi_folders', ['id' => $a->id, 'parent_id' => $pkg->id]);
        $this->putJson($url.$b->id, ['parent_id' => $sibling->id])->assertOk();
        $this->assertDatabaseHas('materi_folders', ['id' => $b->id, 'parent_id' => $sibling->id]);
    }

    public function test_admin_endpoints_reject_non_admin_and_inactive_admin(): void
    {
        $folder = $this->folder('PKG');
        foreach ([$this->user(User::ROLE_TEACHER), $this->user(User::ROLE_ADMIN, 'inactive')] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/v1/admin/materi')->assertForbidden();
            $this->getJson('/api/v1/admin/materi/folders')->assertForbidden();
            $this->postJson('/api/v1/admin/materi/folders', ['name' => 'forbidden', 'parent_id' => $folder->id])->assertForbidden();
            $this->putJson('/api/v1/admin/materi/folders/'.$folder->id, ['name' => 'changed'])->assertForbidden();
        }
        $this->assertDatabaseMissing('materi_folders', ['name' => 'forbidden']);
    }
}
