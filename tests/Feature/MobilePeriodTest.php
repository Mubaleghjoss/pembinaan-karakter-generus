<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Services\KbmPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MobilePeriodTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/kbm/periods';

    private function login(array $abilities = ['*']): User
    {
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 11, 1));
        $role = Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'permissions' => ['*'], 'is_active' => true]);
        $user = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        auth()->forgetGuards();
        $this->withToken($user->createToken('admin', $abilities)->plainTextToken);
        return $user;
    }

    private function staff(): void
    {
        foreach (['smp', 'sma'] as $i => $level) {
            TeacherProfile::create([
                'name' => 'Guru '.$level, 'kelompok' => 'test', 'whatsapp' => '0800'.$i,
                'whatsapp_normalized' => '0800'.$i, 'participation_role' => 'main', 'rombels' => [$level],
                'available_nights' => array_keys(TeacherProfile::NIGHTS), 'consented_at' => now(), 'submitted_at' => now(),
            ]);
        }
    }

    public function test_month_and_custom_range_keep_semester_portions_and_full_constraints(): void
    {
        $admin = $this->login();
        $this->staff();
        \App\Models\MateriTarget::create(['target_grade' => 'smp_7', 'category' => 'makna_al_quran',
            'title' => 'Simulasi', 'description' => 'A;B', 'semester' => 2, 'is_active' => true, 'created_by' => $admin->id]);
        $input = ['month' => '2027-02', 'weekdays' => ['monday', 'friday'], 'times' => ['friday' => '20:15'],
            'excluded_dates' => ['2027-02-01'], 'rooms' => [['name' => 'A', 'capacity' => 50], ['name' => 'B', 'capacity' => 50]]];
        $draft = $this->postJson(self::URL, $input)->assertOk()->assertJsonPath('data.publishable', true)
            ->assertJsonPath('data.coverage.meeting_days', 7)->assertJsonCount(14, 'data.sessions')
            ->assertJsonPath('data.sessions.0.date', '2027-02-05')->assertJsonPath('data.sessions.0.end_time', '21:45')
            ->assertJsonMissingPath('data.sessions.0.profile')->json('data');
        $semester = app(KbmPlanner::class)->build(['semester' => 2, 'start_time' => '19:30', 'excluded_dates' => $input['excluded_dates']]);
        $expected = collect($semester['sessions'])->where('date', '2027-02-05')->keyBy('rombel');
        $saved = json_decode(DB::table('kbm_plans')->where('id', $draft['id'])->value('snapshot'), true);
        $this->assertNotEmpty($expected['smp']['targets']);
        $this->assertSame($expected['smp']['targets'], collect($saved['sessions'])->firstWhere('rombel', 'smp')['targets']);
        $this->postJson(self::URL, ['from' => '2027-02-26', 'to' => '2027-03-01', 'copy_from' => $draft['id']])
            ->assertOk()->assertJsonCount(4, 'data.sessions')->assertJsonPath('data.excluded_dates', [])
            ->assertJsonPath('data.sessions.2.date', '2027-03-01')->assertJsonPath('data.sessions.2.start_time', '19:30');
        TeacherProfile::query()->update(['monthly_limit' => 1]);
        $this->postJson(self::URL, $input)->assertOk()->assertJsonPath('data.publishable', false);
    }

    public function test_period_competencies_rank_minutes_before_unknown_and_respect_limits_and_pins(): void
    {
        $this->login();
        $this->staff();
        $base = TeacherProfile::oldest('id')->firstOrFail();
        $base->update(['public_name' => 'Support', 'competencies' => ['class_support']]);
        foreach (['Unknown' => [], 'Quran' => ['quran'], 'Hadith' => ['hadith'],
            'All' => ['all_materials'], 'Both' => ['quran', 'hadith']] as $i => $skills) {
            $number = '0810'.TeacherProfile::count();
            $base->replicate()->fill(['public_name' => $i, 'competencies' => $skills,
                'whatsapp' => $number, 'whatsapp_normalized' => $number, 'monthly_limit' => 1])->save();
        }
        $input = ['weekdays' => ['monday'], 'minutes' => ['quran' => 20, 'hadits' => 50, 'other' => 20]];
        $data = $this->postJson(self::URL, $input + ['month' => '2027-03'])->assertOk()->json('data');
        $this->assertSame(['All', 'Both', 'Hadith', 'Quran', 'Unknown'],
            collect($data['sessions'])->where('rombel', 'smp')->pluck('teacher')->all());

        $pin = collect($data['teachers'])->firstWhere('name', 'Support')['key'];
        TeacherProfile::query()->update(['monthly_limit' => 4]);
        $range = ['from' => '2027-03-01', 'to' => '2027-03-15', 'pins' => ['2027-03-01@19:30@smp' => $pin]];
        $rows = $this->postJson(self::URL, $input + $range)->assertOk()->json('data.sessions');
        $this->assertSame(['Support', 'All', 'Both'], collect($rows)->where('rombel', 'smp')->pluck('teacher')->all());
    }

    public function test_legacy_draft_routes_only_accept_semester_plans(): void
    {
        $this->login();
        $this->staff();
        $legacy = '/api/v1/kbm/drafts';
        $semester = $this->postJson($legacy, ['semester' => 2, 'start_time' => '19:30'])->assertOk()->json('data.id');
        $id = $this->postJson(self::URL, ['from' => '2027-01-04', 'to' => '2027-01-04'])
            ->assertOk()->assertJsonPath('data.publishable', true)->json('data.id');
        $this->getJson($legacy)->assertOk()->assertJsonCount(1, 'data.records')->assertJsonPath('data.records.0.id', $semester);
        $this->getJson("$legacy/$id")->assertNotFound();
        $this->postJson($legacy, ['from_draft' => $id])->assertNotFound();
        $this->postJson("$legacy/$id/publish", ['confirm' => true])->assertNotFound();
        $this->assertDatabaseCount('kbm_lessons', 0);
        $this->postJson(self::URL.'/'.$id.'/publish', ['confirm' => true])->assertOk();
    }

    public function test_period_draft_is_not_a_semester_dashboard_or_balance_candidate(): void
    {
        $admin = $this->login();
        $this->staff();
        $id = $this->postJson(self::URL, ['month' => '2027-03'])->assertOk()->json('data.id');
        $this->withoutVite()->actingAs($admin, 'web');
        $this->get(route('academic.dashboard'))->assertOk()->assertViewHas('drafts', fn ($drafts) => $drafts->isEmpty());
        $this->get(route('academic.dashboard', ['draft' => $id]))->assertNotFound();
        $this->get(route('staff.kbm.balance', $id))->assertNotFound();
    }

    public function test_manual_versions_pins_room_locks_and_frozen_publication(): void
    {
        $this->login();
        $this->staff();
        $range = ['from' => '2027-01-04', 'to' => '2027-01-04'];
        $draft = $this->postJson(self::URL, $range + ['mode' => 'manual',
            'rooms' => [['name' => 'A', 'capacity' => 50], ['name' => 'B', 'capacity' => 50]]])
            ->assertOk()->assertJsonPath('data.publishable', false)->json('data');
        $this->postJson(self::URL.'/'.$draft['id'].'/publish', ['confirm' => true])->assertConflict();
        $pins = [];
        foreach ($draft['teachers'] as $teacher) {
            $pins['2027-01-04@19:30@'.$teacher['levels'][0]] = $teacher['key'];
        }
        $next = $this->postJson(self::URL, $range + ['copy_from' => $draft['id'], 'pins' => $pins,
            'room_locks' => ['2027-01-04@19:30@smp' => 'B']])->assertOk()->assertJsonPath('data.publishable', true)->json('data');
        $this->assertNotSame($draft['id'], $next['id']);
        $this->getJson(self::URL.'?id='.$draft['id'])->assertOk()->assertJsonPath('data.sessions.0.teacher', null);
        $url = self::URL.'/'.$next['id'].'/publish';
        $this->postJson($url)->assertUnprocessable();
        $this->postJson($url, ['confirm' => true])->assertOk();
        $this->postJson($url, ['confirm' => true])->assertConflict();
        $this->assertDatabaseHas('teacher_schedule_sessions', ['rombel' => 'smp', 'location' => 'B']);
        $this->getJson(self::URL.'?id='.$next['id'])->assertOk()->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.sessions.0.editable', false);
        $this->getJson(self::URL)->assertOk()->assertJsonCount(2, 'data.records');
        $blocked = $this->postJson(self::URL, $range)->assertOk()->assertJsonPath('data.publishable', false)->json('data.id');
        $this->postJson(self::URL.'/'.$blocked.'/publish', ['confirm' => true])->assertConflict();
        $this->assertDatabaseCount('kbm_lessons', 2);
        $this->assertDatabaseCount('teacher_schedule_assignments', 2);
    }

    public function test_scope_staleness_and_invalid_inputs(): void
    {
        $this->login();
        $this->staff();
        foreach ([['month' => '2026-11'], ['from' => '2027-06-30', 'to' => '2027-07-02'],
            ['month' => '2027-02', 'weekdays' => ['sunday']], ['month' => '2027-03', 'times' => ['monday' => '23:00']],
            ['month' => '2027-01', 'excluded_dates' => ['2027-02-01']], ['month' => '2027-01', 'published_rooms' => []]] as $bad) {
            $this->postJson(self::URL, $bad)->assertUnprocessable();
        }
        $id = $this->postJson(self::URL, ['month' => '2026-12'])->assertOk()->assertJsonPath('data.semester', 1)
            ->assertJsonPath('data.publishable', true)->json('data.id');
        TeacherProfile::query()->update(['is_active' => false]);
        $this->getJson(self::URL.'?id='.$id)->assertOk()->assertJsonPath('data.stale', true)->assertJsonPath('data.publishable', false);
        $this->postJson(self::URL.'/'.$id.'/publish', ['confirm' => true])->assertConflict();
        $this->assertDatabaseCount('kbm_lessons', 0);
        $this->login();
        $this->getJson(self::URL.'?id='.$id)->assertNotFound();
        $this->postJson(self::URL, ['month' => '2027-02', 'copy_from' => $id])->assertNotFound();
        $this->postJson(self::URL.'/'.$id.'/publish', ['confirm' => true])->assertNotFound();
        $this->login(['kbm:guru']);
        $this->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL, ['month' => '2027-01'])->assertForbidden();
    }
}
