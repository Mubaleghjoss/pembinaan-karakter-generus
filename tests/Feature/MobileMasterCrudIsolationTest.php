<?php

namespace Tests\Feature;

use App\Models\Karakter;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MobileMasterCrudIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/admin/tugas-pkg/master';

    public function test_mobile_create_list_and_web_update_delete_preserve_other_records(): void
    {
        // Never allow RefreshDatabase to migrate a configured persistent database.
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        $role = Role::query()->firstOrCreate(['name' => User::ROLE_ADMIN], [
            'display_name' => 'Admin', 'permissions' => ['*'], 'is_active' => true,
        ]);
        $admin = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        $sentinel = Karakter::query()->create($this->task('Existing fixture'));
        $before = DB::table('karakter')->where('id', $sentinel->id)->first();

        Sanctum::actingAs($admin);
        $created = $this->postJson(self::API, $this->task('CRUD test fixture'))->assertCreated();
        $id = $created->json('data.id');
        $this->getJson(self::API)->assertOk()->assertJsonFragment(['id' => $id, 'nama' => 'CRUD test fixture']);
        // Legacy PATCH is intentionally link-only, even with a complete payload.
        $url = self::API.'/'.$id;
        $this->patchJson($url, $this->task('Ignored'))->assertOk()->assertJsonPath('data.nama', 'CRUD test fixture');
        $this->assertDatabaseHas('karakter', ['id' => $id, 'nama' => 'CRUD test fixture']);
        $this->patchJson($url.'/details', $this->task('Existing fixture'))->assertUnprocessable();
        $this->patchJson($url.'/details', $this->task('Changed') + ['deskripsi' => 'New'])
            ->assertOk()->assertJsonPath('data.nama', 'Changed');
        $this->patchJson($url.'/details', ['is_active' => false])->assertOk();
        $this->assertDatabaseHas('karakter', ['id' => $id, 'nama' => 'Changed', 'deskripsi' => 'New', 'is_active' => false]);
        $this->deleteJson(self::API.'/'.$id)->assertStatus(405);

        $this->actingAs($admin, 'web')->patchJson('/tugas-pkg/master/'.$id, $this->task('Updated fixture'))
            ->assertOk()->assertJsonPath('data.nama', 'Updated fixture');
        $this->actingAs($admin, 'web')->postJson('/tugas-pkg/master/bulk-action', [
            'ids' => [$id], 'action' => 'hapus',
        ])->assertRedirect();
        $this->assertDatabaseMissing('karakter', ['id' => $id]);
        $this->assertEquals($before, DB::table('karakter')->where('id', $sentinel->id)->first());
    }

    public function test_non_admin_cannot_read_or_create_using_mobile_api(): void
    {
        $role = Role::query()->firstOrCreate(['name' => User::ROLE_TEACHER], [
            'display_name' => 'Pamong', 'permissions' => ['*'], 'is_active' => true,
        ]);
        $sentinel = Karakter::query()->create($this->task('Existing fixture'));
        $before = DB::table('karakter')->where('id', $sentinel->id)->first();
        Sanctum::actingAs(User::factory()->create(['role_id' => $role->id, 'status' => 'active']));
        $this->getJson(self::API)->assertForbidden();
        $this->patchJson(self::API.'/'.$sentinel->id.'/details', ['is_active' => false])->assertForbidden();
        $this->patchJson(self::API.'/'.$sentinel->id.'/details', $this->task('Changed'))->assertForbidden();
        $this->postJson(self::API, $this->task('Forbidden fixture'))->assertForbidden();
        $this->assertDatabaseMissing('karakter', ['nama' => 'Forbidden fixture']);
        $this->assertEquals($before, DB::table('karakter')->where('id', $sentinel->id)->first());
    }

    public function test_web_operations_require_active_admin_and_use_fixed_destinations(): void
    {
        $base = '/mobile/admin/operations/';
        $this->getJson($base.'agenda')->assertUnauthorized();
        foreach ([User::ROLE_TEACHER, User::ROLE_ADMIN] as $name) {
            $role = Role::firstOrCreate(['name' => $name], [
                'display_name' => $name, 'permissions' => ['*'], 'is_active' => true,
            ]);
            $actor = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
            $this->actingAs($actor, 'web');
            if ($name === User::ROLE_TEACHER) {
                $this->getJson($base.'agenda')->assertForbidden();
                $this->postJson('/qr/generate', ['type' => 'bulk'])->assertForbidden();
                $this->postJson('/schedule-reminder')->assertForbidden();
                $actor->pamongPermission()->updateOrCreate(['user_id' => $actor->id], [
                    'menu_permissions' => ['jadwal'], 'crud_permissions' => ['jadwal' => ['view', 'create']],
                ]);
                $actor->unsetRelation('pamongPermission');
                $this->postJson('/schedule-reminder')->assertUnprocessable();
                $this->getJson($base.'agenda')->assertForbidden();
            }
        }
        foreach (['agenda' => 'schedule-reminder', 'attendance' => 'attendance-schedule',
            'student-qr' => 'qr/generate', 'rpp' => 'materi', 'quran' => 'tracer-bacaan-quran'] as $key => $path) {
            $this->get($base.$key.'?redirect=https://invalid.example&siswa_id=10')->assertRedirect('/'.$path);
        }
        $this->getJson($base.'other')->assertNotFound();
        $actor->status = 'inactive';
        $this->actingAs($actor, 'web')->getJson($base.'agenda')->assertForbidden();
    }

    public function test_admin_schedule_and_agenda_web_mutations_are_record_scoped(): void
    {
        $role = Role::firstOrCreate(['name' => User::ROLE_ADMIN], [
            'display_name' => 'Admin', 'permissions' => ['*'], 'is_active' => true,
        ]);
        $this->actingAs(User::factory()->create(['role_id' => $role->id, 'status' => 'active']), 'web');
        foreach ([
            ['/attendance-schedule', \App\Models\AttendanceSchedule::class, 'name', [
                'days' => ['monday'], 'open_time' => '07:00', 'late_threshold' => '07:30', 'close_time' => '08:00',
            ]],
            ['/schedule-reminder', \App\Models\ScheduleReminder::class, 'title', []],
        ] as [$url, $model, $label, $extra]) {
            $fields = $extra + ['start_date' => '2027-01-04', 'target_audience' => 'siswa', 'is_active' => false];
            foreach (['Sentinel', 'Fixture'] as $name) {
                $this->post($url, [$label => $name] + $fields)->assertSessionHasNoErrors()->assertRedirect();
            }
            $sentinel = $model::where($label, 'Sentinel')->firstOrFail();
            $item = $model::where($label, 'Fixture')->firstOrFail();
            $this->put($url.'/'.$item->id, [$label => 'Updated'] + $fields)->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame('Updated', $item->fresh()->{$label});
            $this->delete($url.'/'.$item->id)->assertRedirect();
            $this->assertFalse($model::whereKey($item->id)->exists());
            $this->assertSame($sentinel->getAttributes(), $sentinel->fresh()->getAttributes());
        }
    }

    private function task(string $name): array
    {
        return ['nama' => $name, 'kategori' => 'harian', 'poin' => 10, 'jenis_penyelesaian' => 'checklist'];
    }
}
