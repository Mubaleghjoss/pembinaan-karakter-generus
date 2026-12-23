<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\ScheduleReminder;
use App\Models\Siswa;
use App\Models\User;
use App\Services\AdminDeskHome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

final class AdminDeskHomeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027, 1, 31)->setTime(10, 0));
    }

    private function staff(string $name): User
    {
        $role = Role::firstOrCreate(['name' => $name], ['display_name' => $name, 'permissions' => ['*'], 'is_active' => true]);

        return User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }

    public function test_search_and_navigation_are_admin_only(): void
    {
        $url = route('desk.search', ['q' => 'Ayu']);
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($this->staff('teacher'))->getJson($url)->assertForbidden();
        $this->get('/dashboard')->assertOk()->assertDontSee('id="desk-search"', false)->assertDontSee('Antrean kerja Admin');
        $this->actingAs($this->staff('admin'))->get('/dashboard')->assertOk()
            ->assertSee('Antrean kerja Admin')->assertSee('id="desk-search"', false)
            ->assertSee('desk-group')->assertSee('Jadwal bulan depan belum terbit');
    }

    public function test_search_projects_only_active_names_and_titles_and_disallows_wildcards(): void
    {
        $admin = $this->staff('admin');
        Siswa::factory()->create(['nama' => 'Ayu Sari', 'phone' => '08123123000', 'status' => 'active', 'is_active' => true]);
        Siswa::factory()->create(['nama' => 'Ayu Hidden', 'status' => 'active', 'is_active' => false]);
        ScheduleReminder::create([
            'title' => 'Agenda Ayu', 'description' => 'Private notes', 'created_by' => $admin->id,
            'start_date' => '2027-02-01', 'end_date' => '2027-02-01', 'target_audience' => 'all', 'is_active' => true,
        ]);
        $this->actingAs($admin)->getJson(route('desk.search', ['q' => 'Ayu']))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('groups.Generus.0', [
                'label' => 'Ayu Sari', 'url' => route('desk.people', ['type' => 'generus', 'q' => 'Ayu Sari'], false),
            ])->assertJsonPath('groups.Agenda.0.url', route('desk.calendar', ['month' => '2027-02', 'date' => '2027-02-01'], false))
            ->assertDontSee('Hidden')->assertDontSee('08123123000')->assertDontSee('Private notes');
        foreach (['A', 'A%', '__', ['Ayu'], str_repeat('x', 65)] as $term) {
            $this->getJson(route('desk.search', ['q' => $term]))->assertOk()->assertJsonCount(0, 'groups');
        }
    }

    public function test_queue_counts_only_published_live_sessions_and_eligible_teachers(): void
    {
        $admin = $this->staff('admin');
        Siswa::factory()->create(['status' => 'active', 'is_active' => true, 'foto_path' => null]);
        Siswa::factory()->create(['status' => 'active', 'is_active' => false, 'foto_path' => null]);
        $teacher = DB::table('teacher_profiles')->insertGetId([
            'name' => 'Guru', 'kelompok' => 'test', 'whatsapp' => '0800', 'whatsapp_normalized' => '0800',
            'participation_role' => 'main', 'consented_at' => now(), 'submitted_at' => now(), 'is_active' => true,
        ]);
        $period = DB::table('teacher_schedule_periods')->insertGetId([
            'month' => '2027-02-01', 'created_by' => $admin->id, 'status' => 'draft',
        ]);
        $id = DB::table('teacher_schedule_sessions')->insertGetId([
            'period_id' => $period, 'session_date' => '2027-02-01', 'rombel' => 'k7',
            'start_time' => '18:00', 'end_time' => '19:00', 'status' => 'scheduled',
        ]);
        DB::table('teacher_schedule_assignments')->insert([
            'session_id' => $id, 'teacher_profile_id' => $teacher, 'role' => 'main', 'confirmation_status' => 'declined',
            'confirmation_token_hash' => 'hash', 'confirmation_token_encrypted' => 'secret',
        ]);
        $desk = app(AdminDeskHome::class);
        $this->assertSame(0, $desk->summary()['declined']);
        DB::table('teacher_schedule_periods')->where('id', $period)->update(['status' => 'published']);
        $data = $desk->summary();
        $this->assertSame('2027-02', $data['next']);
        $this->assertSame(1, $data['incomplete']);
        $this->assertSame(1, $data['declined']);
        $this->assertSame(1, $data['unscheduled']);
        $this->assertCount(1, $data['upcoming']);
        DB::table('teacher_schedule_assignments')->where('session_id', $id)->update(['confirmation_status' => 'confirmed']);
        $this->assertSame(0, $desk->summary()['unscheduled']);
    }
}
