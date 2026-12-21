<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class KbmSavedDraftsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/kbm/drafts';

    private function admin(): User
    {
        $role = Role::firstOrCreate(['name' => 'admin'], [
            'display_name' => 'Admin', 'permissions' => ['*'], 'is_active' => true,
        ]);
        return User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }

    private function save(User $owner, bool $published = false): string
    {
        $id = (string) Str::uuid();
        DB::table('kbm_plans')->insert([
            'id' => $id, 'created_by' => $owner->id, 'created_at' => '2026-12-01 12:00:00',
            'published_at' => $published ? now() : null,
            'settings' => json_encode(['semester' => 2, 'start_time' => '19:30', 'private' => 'hidden']),
            'snapshot' => json_encode(['sessions' => [], 'gaps' => ['guru'], 'private' => 'hidden']),
        ]);
        return $id;
    }

    public function test_only_own_unpublished_metadata_is_returned_in_stable_pages(): void
    {
        $admin = $this->admin();
        $foreign = $this->save($this->admin());
        $this->save($admin, true);
        $this->withToken($admin->createToken('admin')->plainTextToken);
        $this->getJson(self::URL)->assertOk()->assertJsonCount(0, 'data.records');
        $ids = [];
        for ($i = 0; $i < 11; $i++) {
            $ids[] = $this->save($admin);
        }
        rsort($ids, SORT_STRING);
        $response = $this->getJson(self::URL.'?page=1&created_by=0')->assertOk();
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $response->assertExactJson(['role' => 'admin', 'data' => [
            'page' => 1, 'more' => true, 'records' => array_map(fn ($id) => [
                'id' => $id, 'semester' => 2, 'start_time' => '19:30', 'created_at' => '2026-12-01 12:00:00',
            ], array_slice($ids, 0, 10)),
        ]]);
        $this->getJson(self::URL.'?page=2')->assertOk()->assertJsonCount(1, 'data.records')
            ->assertJsonPath('data.records.0.id', $ids[10])->assertJsonPath('data.more', false);
        $this->getJson(self::URL.'?page=0')->assertUnprocessable();
        $this->getJson(self::URL.'/'.$foreign)->assertNotFound();
        $this->postJson(self::URL, ['from_draft' => $foreign])->assertNotFound();
        $this->postJson(self::URL.'/'.$foreign.'/publish', ['confirm' => true])->assertNotFound();
        $this->assertDatabaseCount('kbm_plans', 13);
        $this->assertDatabaseHas('kbm_plans', ['id' => $foreign, 'published_at' => null]);
    }

    public function test_requires_authenticated_admin_with_full_ability(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $admin = $this->admin();
        auth()->forgetGuards();
        $this->withToken($admin->createToken('restricted', ['kbm:guru'])->plainTextToken)
            ->getJson(self::URL)->assertForbidden();
        $admin->update(['must_change_password' => true]);
        auth()->forgetGuards();
        $this->withToken($admin->createToken('admin')->plainTextToken)->getJson(self::URL)->assertForbidden();
    }
}
