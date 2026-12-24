<?php

namespace Tests\Feature;

use App\Models\PamongPermission;
use App\Models\Role;
use App\Models\User;
use App\Support\OperationalMobileNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AcademicDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027, 1, 15));
    }

    private function staff(string $name = 'admin'): User
    {
        $role = Role::firstOrCreate(['name' => $name], [
            'display_name' => $name, 'permissions' => ['*'], 'is_active' => true,
        ]);

        return User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }

    private function plan(User $owner, array $sessions, bool $published = false): string
    {
        $id = (string) Str::uuid();
        DB::table('kbm_plans')->insert([
            'id' => $id, 'created_by' => $owner->id, 'settings' => '{}', 'created_at' => now(),
            'published_at' => $published ? now() : null,
            'snapshot' => json_encode(['sessions' => $sessions, 'gaps' => ['conflict']]),
        ]);

        return $id;
    }

    public function test_only_selected_owned_unpublished_snapshot_contributes_to_cards(): void
    {
        $admin = $this->staff();
        $foreign = $this->plan($this->staff(), []);
        $published = $this->plan($admin, [], true);
        $row = ['profile' => 7, 'minutes' => ['other' => 30], 'targets' => [['key' => 'one']]];
        $selected = $this->plan($admin, [$row, $row, ['profile' => null]]);
        $this->travel(1)->minute();
        $latest = $this->plan($admin, []);
        $this->actingAs($admin)->get('/akademik')->assertOk()->assertViewHas('id', $latest);
        $response = $this->get('/akademik?draft='.$selected)->assertOk()
            ->assertDontSee($foreign)->assertDontSee($published)->assertSee('sesi format lama')
            ->assertViewHas('draft', [
                'sessions' => 3, 'gaps' => 1, 'teachers' => 1, 'vacant' => 1, 'withTargets' => 2, 'legacy' => 1,
            ]);
        foreach (['review', 'balance', 'rpp'] as $page) {
            $response->assertSee(route('staff.kbm.'.$page, ['id' => $selected]), false);
        }
        foreach ([$foreign, $published, 'invalid', (string) Str::uuid()] as $invalid) {
            $this->get('/akademik?draft='.$invalid)->assertNotFound();
        }
    }

    public function test_live_counts_use_published_session_month_not_journal_creation_month_or_number_of_writers(): void
    {
        $admin = $this->staff();
        $plan = $this->plan($admin, [], true);
        $period = DB::table('teacher_schedule_periods')->insertGetId([
            'month' => '2027-01-01', 'status' => 'published', 'created_by' => $admin->id,
        ]);
        foreach ([1, 2, 3] as $day) {
            $session = DB::table('teacher_schedule_sessions')->insertGetId([
                'period_id' => $period, 'session_date' => '2027-01-0'.$day, 'rombel' => 'smp',
                'start_time' => '19:30', 'end_time' => '21:00', 'status' => $day === 3 ? 'cancelled' : 'scheduled',
            ]);
            $lesson = (string) Str::uuid();
            DB::table('kbm_lessons')->insert([
                'id' => $lesson, 'plan_id' => $plan, 'session_id' => $session,
                'targets' => '[]', 'minutes' => $day === 2 ? null : '{"other":30}',
            ]);
            foreach ([1, 2] as $writer) {
                DB::table('kbm_journals')->insert([
                    'lesson_id' => $lesson, 'owner_type' => 'user', 'owner_id' => $writer,
                    'role' => $day === 2 ? 'admin' : 'guru', 'entry' => 'private-entry', 'created_at' => '2027-02-01',
                ]);
            }
        }
        $this->actingAs($admin)->get('/akademik?month=2027-01')->assertOk()->assertDontSee('private-entry')
            ->assertSee('Belum ada draf pribadi')->assertSee('1 / 2')
            ->assertViewHas('live', ['sessions' => 2, 'linked' => 2, 'journals' => 1, 'legacy' => 1]);
        $this->get('/akademik?month=2027-02')->assertOk()->assertSee('Belum ada jadwal terbit');
        $this->get('/akademik?month=2027-13')->assertStatus(422);
    }

    public function test_admin_activities_and_guided_setup(): void
    {
        $home = $this->actingAs($this->staff())->get(route('dashboard'))->assertOk()
            ->assertSee('Kegiatan inti Admin')->assertSee('Baca Qur’an')->assertSee('id="antrean"', false);
        foreach (['tugas-pkg.index', 'tugas-pkg.verification', 'quran.index', 'presensi.index',
            'materi.index', 'academic.dashboard', 'siswa.index', 'calendar.index', 'desk.calendar'] as $link) {
            $home->assertSee(route($link));
        }
        $this->get(route('desk.calendar', ['month' => '2027-01']))->assertOk()
            ->assertSee('aria-label="Menu terkait"', false)->assertSee(route('staff.kbm.wizard'));
        $this->get(route('staff.kbm.wizard'))->assertOk()->assertSeeInOrder([
            '1. Kelas & ruang', '2. Guru & kesediaan', '3. Kalender & jadwal', '4. Materi & RPP',
            '5. Plotting otomatis', '6. Periksa & terbitkan', 'Buat draf dan pratinjau',
        ], false);
        $this->assertDatabaseCount('kbm_plans', 0);
    }

    public function test_admin_menu_is_unique_and_pamong_keeps_existing_permissions(): void
    {
        $this->get('/akademik')->assertRedirect();
        $admin = $this->staff();
        $this->actingAs($admin)->get('/akademik')->assertOk()->assertSee('Kegiatan & KBM');
        $menu = app(OperationalMobileNavigation::class);
        $request = Request::create('/akademik');
        $route = app('router')->getRoutes()->match($request);
        $request->setRouteResolver(static fn () => $route);
        $navigation = $menu->build($admin, $request);
        $sections = collect($navigation['sheet_sections']);
        $academic = $sections->sole('label', 'Kegiatan & KBM')['items'];
        $urls = $sections->pluck('items')->flatten(1)->pluck('url');
        foreach ($academic as $item) {
            $this->assertSame(1, $urls->filter(fn ($url) => $url === $item['url'])->count());
        }
        $this->assertSame([route('desk.calendar')], array_column($academic, 'url'));
        $this->assertTrue($academic[0]['active']);
        $this->assertNotContains(route('academic.dashboard'), $urls);
        $this->assertSame(route('academic.dashboard'), collect($navigation['admin_tabs'])->sole('active', true)['url']);
        $pamong = $this->staff(User::ROLE_TEACHER);
        PamongPermission::create(['user_id' => $pamong->id, 'menu_permissions' => ['materi', 'teacher_scheduling'], 'crud_permissions' => []]);
        $sections = collect($menu->build($pamong->fresh('role'), Request::create('/dashboard'))['sheet_sections']);
        $this->assertFalse($sections->contains('label', 'Akademik'));
        $labels = $sections->pluck('items')->flatten(1)->pluck('label');
        $this->assertTrue($labels->contains('Materi'));
        $this->assertFalse($labels->contains('Pendataan & Jadwal Guru'));
        $pamong->pamongPermission()->update(['crud_permissions' => ['teacher_scheduling' => ['view']]]);
        $permitted = $menu->build($pamong->fresh('role'), Request::create('/dashboard'));
        $this->assertTrue(collect($permitted['sheet_sections'])->pluck('items')->flatten(1)->pluck('label')->contains('Pendataan & Jadwal Guru'));
        $this->actingAs($pamong)->getJson('/akademik')->assertForbidden();
    }
}
