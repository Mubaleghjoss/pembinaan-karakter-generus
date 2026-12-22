<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Services\KbmGroups;
use App\Services\KbmPlanner;
use App\Services\KbmTargets;
use Carbon\CarbonPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class AcademicBalanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 12, 20));
    }

    private function admin(): User
    {
        $role = Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'permissions' => ['*'], 'is_active' => true]);
        return User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }

    private function teacher(string $name, array $attributes = []): TeacherProfile
    {
        return TeacherProfile::create($attributes + [
            'name' => $name, 'kelompok' => 'test', 'whatsapp' => '0800', 'whatsapp_normalized' => '0800'.(TeacherProfile::count() + 1),
            'participation_role' => 'main', 'rombels' => ['smp'], 'available_nights' => array_keys(TeacherProfile::NIGHTS),
            'consented_at' => now(), 'submitted_at' => now(),
        ]);
    }

    private function draft(User $owner, TeacherProfile $first): string
    {
        $excluded = [];
        foreach (CarbonPeriod::create('2027-01-01', '2027-06-30') as $date) {
            if (!in_array($date->toDateString(), ['2027-01-01', '2027-02-01', '2027-03-01', '2027-04-02'])) {
                $excluded[] = $date->toDateString();
            }
        }
        $settings = ['semester' => 2, 'start_time' => '19:30', 'minutes' => KbmTargets::DEFAULTS, 'excluded_dates' => $excluded,
            'pins' => ['2027-01-01@19:30@smp' => KbmGroups::teacherKey($first->id)],
            'cleared_teachers' => ['2027-03-01@19:30@smp' => true]];
        $id = (string) Str::uuid();
        DB::table('kbm_plans')->insert([
            'id' => $id, 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
            'settings' => json_encode($settings), 'snapshot' => json_encode(app(KbmPlanner::class)->build($settings)),
        ]);
        return $id;
    }

    public function test_simulation_only_revises_selected_automatic_sessions_and_round_trips(): void
    {
        $owner = $this->admin();
        $a = $this->teacher('Alpha');
        $this->teacher('Cadangan', ['participation_role' => 'backup']);
        $this->teacher('Jumat', ['available_nights' => ['friday'], 'night_priorities' => ['friday' => 9]]);
        $b = $this->teacher('Beta', ['monthly_limit' => 1]);
        $id = $this->draft($owner, $a);
        $source = DB::table('kbm_plans')->first();
        $url = route('staff.kbm.balance', $id);
        $preview = $this->actingAs($owner)->get($url.'?month=2027-02')->assertOk()->assertViewHas('changed', 1)
            ->assertSee('Dikosongkan')->assertSee('Di luar pilihan')->assertDontSee('Cadangan')->assertSee('#slot-2027-02-01@19:30@smp');
        $this->assertDatabaseCount('kbm_plans', 1);
        $form = ['simulation' => $preview->viewData('token'), 'month' => '2027-02', 'confirm' => '1'];
        $this->post($url, $form + ['pins' => ['hacked']])->assertUnprocessable();
        $this->post($url, ['month' => '2027-04'] + $form)->assertStatus(409);
        $this->post($url, $form)->assertRedirect();
        $this->assertDatabaseCount('kbm_plans', 2);
        $this->assertEquals($source, DB::table('kbm_plans')->where('id', $id)->first());
        $new = DB::table('kbm_plans')->where('id', '!=', $id)->first();
        $settings = json_decode($new->settings, true);
        $this->assertSame(KbmGroups::teacherKey($a->id), $settings['pins']['2027-01-01@19:30@smp']);
        $this->assertSame(KbmGroups::teacherKey($b->id), $settings['pins']['2027-02-01@19:30@smp']);
        $this->assertTrue($settings['cleared_teachers']['2027-03-01@19:30@smp']);
        $this->assertCount(2, $settings['pins']);
        $this->assertEquals(app(KbmPlanner::class)->build($settings), json_decode($new->snapshot, true));
        $this->assertNull($new->published_at);
        $this->assertDatabaseCount('kbm_lessons', 0);
    }

    public function test_foreign_published_and_stale_drafts_cannot_be_applied(): void
    {
        $owner = $this->admin();
        $a = $this->teacher('Alpha');
        $b = $this->teacher('Beta');
        $id = $this->draft($owner, $a);
        $url = route('staff.kbm.balance', $id);
        $this->actingAs($this->admin())->get($url)->assertNotFound();
        $preview = $this->actingAs($owner)->get($url)->assertOk()->assertViewHas('changed', 1);
        $form = ['simulation' => $preview->viewData('token'), 'confirm' => '1'];
        $b->update(['is_active' => false]);
        $this->post($url, $form)->assertStatus(409);
        DB::table('kbm_plans')->where('id', $id)->update(['published_at' => now()]);
        $this->post($url, $form)->assertStatus(409);
        $this->assertDatabaseCount('kbm_plans', 1);
    }
}
