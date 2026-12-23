<?php

namespace Tests\Feature;

use App\Models\AttendanceSchedule;
use App\Models\Presensi;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GenerusCalendarSchedulesTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/calendar/events?start=2027-01-01&end=2027-02-01';

    private function seedKbm(): void
    {
        $owner = User::factory()->create();
        $plan = (string) Str::uuid();
        DB::table('kbm_plans')->insert([
            'id' => $plan, 'created_by' => $owner->id, 'published_at' => now(),
            'settings' => '{}', 'snapshot' => '{}',
        ]);
        $periods = [];
        foreach (['2027-01' => 'published', '2027-02' => 'draft'] as $month => $status) {
            $periods[$month] = DB::table('teacher_schedule_periods')->insertGetId([
                'month' => $month.'-01', 'created_by' => $owner->id, 'status' => $status,
            ]);
        }
        foreach ([
            ['2027-01-01', 'k7-10', 'scheduled'],
            ['2027-01-02', 'k8-9', 'scheduled'],
            ['2027-01-03', 'smp', 'cancelled'],
            ['2027-01-04', 'sma', 'scheduled'],
            ['2027-02-01', 'smp', 'scheduled'],
        ] as [$date, $group, $status]) {
            $session = DB::table('teacher_schedule_sessions')->insertGetId([
                'period_id' => $periods[substr($date, 0, 7)], 'session_date' => $date,
                'rombel' => $group, 'start_time' => '18:30', 'end_time' => '20:00',
                'status' => $status, 'notes' => 'private notes',
            ]);
            DB::table('kbm_lessons')->insert([
                'id' => (string) Str::uuid(), 'session_id' => $session, 'plan_id' => $plan,
                'targets' => '[{"grade":"sma_10","title":"private target"}]',
            ]);
        }
    }

    public function test_only_published_own_grade_sessions_are_added_without_private_fields(): void
    {
        $this->seedKbm();
        $student = Siswa::factory()->create(['school_grade' => 'smp_7']);
        Presensi::factory()->create(['siswa_id' => $student->id, 'tanggal' => '2027-01-05']);
        Sanctum::actingAs($student, ['siswa']);
        $this->getJson(self::URL.'&school_grade=sma_11&rombel=sma')
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.type', 'kbm')->assertJsonPath('data.0.title', 'KBM Generus')
            ->assertJsonPath('data.0.start', '2027-01-01T18:30:00')
            ->assertJsonPath('data.0.end', '2027-01-01T20:00:00')
            ->assertJsonPath('data.0.details', ['school_grade' => 'smp_7', 'rombel' => 'k7-10'])
            ->assertJsonPath('data.1.type', 'presensi')->assertDontSee('private');
    }

    public function test_monthly_pkg_requires_dated_active_matching_windows_and_deduplicates(): void
    {
        foreach ([[], ['target_audience' => 'all'], ['is_active' => false, 'open_time' => '06:00'],
            ['target_audience' => 'pamong', 'open_time' => '07:00'], ['start_date' => null, 'end_date' => null]] as $override) {
            AttendanceSchedule::create($override + [
                'name' => 'Internal', 'target_audience' => 'siswa', 'is_active' => true,
                'start_date' => '2027-01-31', 'end_date' => '2027-02-08', 'days' => ['monday'],
                'open_time' => '08:00', 'close_time' => '10:00', 'description' => 'private notes',
            ]);
        }
        Sanctum::actingAs(Siswa::factory()->create(), ['siswa']);
        $this->getJson(self::URL)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'pkg_monthly')->assertJsonPath('data.0.title', 'PKG Bulanan Generus')
            ->assertJsonPath('data.0.start', '2027-02-01T08:00:00')->assertJsonPath('data.0.end', '2027-02-01T10:00:00')
            ->assertJsonPath('data.0.details', ['open_time' => '08:00', 'close_time' => '10:00'])
            ->assertDontSee('private');
    }

    public function test_authenticated_parent_only_sees_published_kbm_for_own_child(): void
    {
        $this->seedKbm();
        $child = Siswa::factory()->create(['school_grade' => 'smp_7']);
        $other = Siswa::factory()->create(['school_grade' => 'smp_8']);
        $this->withToken($child->createToken('mobile', ['ortu'])->plainTextToken)
            ->getJson(self::URL.'&school_grade=smp_8&siswa_id='.$other->id)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.actor', 'ortu')
            ->assertJsonPath('data.0.details.rombel', 'k7-10')->assertDontSee('private');
    }

    public function test_non_persisted_parent_ambiguous_and_staff_tokens_do_not_receive_either_schedule(): void
    {
        $this->seedKbm();
        AttendanceSchedule::create(['name' => 'PKG', 'start_date' => '2027-01-01', 'end_date' => '2027-01-01',
            'target_audience' => 'all', 'is_active' => true]);
        $student = Siswa::factory()->create(['school_grade' => 'smp_7']);
        foreach ([[$student, ['ortu']], [$student, ['siswa', 'ortu']], [User::factory()->create(), ['*']]] as [$actor, $abilities]) {
            Sanctum::actingAs($actor, $abilities);
            $this->getJson(self::URL)->assertOk()->assertJsonMissing(['type' => 'kbm'])->assertJsonMissing(['type' => 'pkg_monthly']);
        }
    }
}
