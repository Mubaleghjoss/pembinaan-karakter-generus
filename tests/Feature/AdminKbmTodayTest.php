<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Siswa;
use App\Models\User;
use App\Services\AdminKbmToday;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminKbmTodayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
        $this->travelTo(now('UTC')->setDate(2027, 1, 3)->setTime(23, 30)); // 06:30 WIB, Jan 4
    }

    private function user(string $name): User
    {
        $role = Role::firstOrCreate(['name' => $name], ['display_name' => $name, 'permissions' => ['*'], 'is_active' => true]);

        return User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }

    public function test_dashboard_only_exposes_the_panel_to_admins(): void
    {
        $this->actingAs($this->user('teacher'))->get('/dashboard')->assertOk()
            ->assertViewHas('adminToday', fn ($data) => $data === null)->assertDontSee('KBM hari ini');
        $this->actingAs($this->user('admin'))->get('/dashboard')->assertOk()
            ->assertSeeInOrder(['Kegiatan utama', 'KBM hari ini', 'Belum ada sesi terbit hari ini.', 'Antrean Verifikasi'])
            ->assertDontSee('Prioritas KBM');
    }

    public function test_published_sessions_and_action_links_use_jakarta_time_and_distinct_people(): void
    {
        $admin = $this->user('admin');
        $period = DB::table('teacher_schedule_periods')->insertGetId([
            'month' => '2027-01-01', 'created_by' => $admin->id, 'status' => 'draft',
        ]);
        $plan = (string) Str::uuid();
        DB::table('kbm_plans')->insert(['id' => $plan, 'settings' => '{}', 'snapshot' => '{}', 'created_by' => $admin->id]);
        $teacher = DB::table('teacher_profiles')->insertGetId([
            'name' => 'PrivateTeacher', 'kelompok' => 'test', 'whatsapp' => '0800', 'whatsapp_normalized' => '0800',
            'participation_role' => 'main', 'consented_at' => now(), 'submitted_at' => now(),
        ]);
        foreach (['smp_7', 'smp_8'] as $grade) {
            Siswa::factory()->create(['school_grade' => $grade, 'status' => 'active', 'is_active' => true]);
        }
        Siswa::factory()->create(['school_grade' => 'smp_7', 'status' => 'active', 'is_active' => false]);

        foreach ([
            ['2027-01-04', '05:00', '05:30', 'confirmed'],
            ['2027-01-04', '05:30', '06:00', 'declined'],
            ['2027-01-04', '06:00', '07:00', 'pending'],
            ['2027-01-03', '05:00', '06:00', 'pending'],
            ['2027-01-04', '04:00', '04:30', 'pending'],
        ] as $i => [$date, $start, $end, $status]) {
            $session = DB::table('teacher_schedule_sessions')->insertGetId([
                'period_id' => $period, 'session_date' => $date, 'rombel' => 'k7', 'start_time' => $start,
                'end_time' => $end, 'status' => $i === 4 ? 'cancelled' : 'scheduled',
            ]);
            $lesson = (string) Str::uuid();
            DB::table('kbm_lessons')->insert(['id' => $lesson, 'session_id' => $session, 'plan_id' => $plan, 'targets' => '[]']);
            $assignment = DB::table('teacher_schedule_assignments')->insertGetId([
                'session_id' => $session, 'teacher_profile_id' => $teacher, 'role' => 'main', 'confirmation_status' => $status,
                'confirmation_token_hash' => (string) Str::uuid(), 'confirmation_token_encrypted' => 'PrivateToken',
            ]);
            if ($i < 2) {
                DB::table('kbm_journals')->insert([
                    'lesson_id' => $lesson, 'owner_type' => 'user', 'owner_id' => $admin->id,
                    'role' => $i === 0 ? 'guru' : 'pamong', 'entry' => 'PrivateEntry',
                ]);
                DB::table('teacher_schedule_requests')->insert([
                    'assignment_id' => $assignment, 'teacher_profile_id' => $teacher, 'request_type' => 'unable',
                    'reason' => 'PrivateReason', 'status' => $i === 0 ? 'approved' : 'pending',
                ]);
            }
        }
        $service = app(AdminKbmToday::class);
        $this->assertSame(0, $service->summary()['sessions']);
        DB::table('teacher_schedule_periods')->where('id', $period)->update(['status' => 'published']);
        $data = $service->summary();
        $this->assertSame([
            'month' => '2027-01', 'sessions' => 3, 'teachers' => 1, 'pending' => 1,
            'students' => 1, 'vacant' => 1, 'missing' => 1, 'requests' => 1,
        ], $data);
        $this->view('dashboard.admin-today', ['adminToday' => $data])
            ->assertSee(route('academic.substitutions'))->assertSee(route('teacher-planning.index', ['month' => '2027-01']))
            ->assertSee(route('academic.monitor', ['month' => '2027-01']))->assertDontSee('Private')->assertDontSee('Verifikasi');
        $this->travel(31)->minutes();
        $this->assertSame(2, $service->summary()['missing']);
    }
}
