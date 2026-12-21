<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Services\KbmTargets;
use Carbon\CarbonPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class KbmWebPlottingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 12, 20));
    }

    private function user(string $name = 'admin'): User
    {
        $role = Role::firstOrCreate(['name' => $name], ['display_name' => $name, 'permissions' => ['*'], 'is_active' => true]);
        return User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }

    private function draft(): string
    {
        $excluded = [];
        foreach (CarbonPeriod::create('2027-01-02', '2027-06-30') as $day) {
            $excluded[] = $day->toDateString();
        }
        return $this->post(route('staff.kbm.draft'), [
            'semester' => '2', 'start_time' => '19:30', 'minutes' => KbmTargets::DEFAULTS,
            'holidays' => implode("\n", $excluded),
        ])->assertRedirect()->headers->get('Location');
    }

    public function test_admin_menu_lists_only_own_unpublished_drafts_and_get_does_not_revise(): void
    {
        $owner = $this->user();
        $this->actingAs($owner);
        $url = $this->draft();
        $published = $this->draft();
        DB::table('kbm_plans')->where('id', basename($published))->update(['published_at' => now()]);
        $other = $this->user();
        $this->actingAs($other);
        $foreign = $this->draft();
        $this->actingAs($owner)->get('/kbm?created_by='.$other->id)->assertOk()
            ->assertSee('Rencana jadwal KBM')->assertSee(route('staff.kbm.wizard'))
            ->assertSee('Plotting guru')->assertSee(route('teacher-materials.index'))
            ->assertSee($url.'#plotting')->assertDontSee($foreign)->assertDontSee($published);
        $this->get($published)->assertOk()->assertDontSee('name="pin[slot]"', false);
        $this->get($foreign)->assertNotFound();
        $this->post(route('staff.kbm.draft'), ['from_draft' => basename($foreign), 'confirm_clear' => '1',
            'clear_teacher' => ['slot' => '2027-01-01@19:30@smp']])->assertNotFound();
        $this->actingAs($this->guru('C'))->get(route('guru.kbm.index'))->assertOk()
            ->assertDontSee('Plotting guru')->assertDontSee('Rencana jadwal KBM')->assertDontSee(route('teacher-materials.index'));
        $this->post(route('staff.kbm.draft'), ['from_draft' => basename($url)])->assertForbidden();
        $this->assertDatabaseCount('kbm_plans', 3);
    }

    private function guru(string $name): User
    {
        $guru = $this->user('guru');
        TeacherProfile::create(['user_id' => $guru->id, 'name' => 'Guru '.$name, 'kelompok' => 'test',
            'whatsapp' => '0800', 'whatsapp_normalized' => '0800'.$guru->id, 'participation_role' => 'main',
            'rombels' => ['smp'], 'available_nights' => array_keys(TeacherProfile::NIGHTS),
            'consented_at' => now(), 'submitted_at' => now()]);
        return $guru;
    }

    public function test_plotting_forms_create_private_revisions_without_web_fields_or_publication(): void
    {
        $this->guru('A');
        $this->guru('B');
        $this->actingAs($this->user());
        $url = $this->draft();
        $plan = $this->get($url)->assertOk()->assertSee('Hapus penugasan')->assertSee('Kembalikan ke otomatis')
            ->assertSee('1 sesi terisi')->viewData('plan');
        $row = collect($plan['sessions'])->firstWhere('rombel', 'smp');
        $slot = $row['slot'];
        $other = $plan['teachers']->firstWhere('key', '!=', $row['teacher_key'])['key'];
        $endpoint = route('staff.kbm.draft');
        $revise = function (string $id, array $patch) use ($endpoint) {
            $location = $this->post($endpoint, ['from_draft' => $id, '_token' => csrf_token(), '_method' => 'POST'] + $patch)
                ->assertRedirect()->headers->get('Location');
            $this->assertStringEndsWith('#plotting', $location);
            return $this->get(explode('#', $location)[0])->assertOk()->viewData('plan');
        };
        $pin = $revise($plan['id'], ['pin' => ['slot' => $slot, 'teacher' => $other]]);
        $this->assertSame($other, $pin['pins'][$slot]);
        $clear = ['clear_teacher' => ['slot' => $slot]];
        $this->post($endpoint, ['from_draft' => $pin['id']] + $clear)->assertUnprocessable();
        $empty = $revise($pin['id'], $clear + ['confirm_clear' => '1']);
        $this->assertTrue(collect($empty['sessions'])->firstWhere('slot', $slot)['teacher_cleared']);
        $this->assertFalse($empty['publishable']);
        $auto = $revise($empty['id'], ['pin' => ['slot' => $slot, 'teacher' => '']]);
        $this->assertNotNull(collect($auto['sessions'])->firstWhere('slot', $slot)['teacher_key']);
        $this->assertArrayNotHasKey($slot, $auto['pins'] ?? []);
        $this->assertDatabaseCount('kbm_plans', 4);
        $this->assertDatabaseCount('kbm_lessons', 0);
        foreach (DB::table('kbm_plans')->get() as $saved) {
            $this->assertNull($saved->published_at);
            $this->assertEmpty(array_intersect(['_token', '_method', 'confirm_clear'], array_keys(json_decode($saved->settings, true))));
        }
    }
}
