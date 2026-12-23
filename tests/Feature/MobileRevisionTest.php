<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\TeacherProfile;
use App\Models\TeacherScheduleAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MobileRevisionTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/kbm/revisions';

    private function publish(): TeacherScheduleAssignment
    {
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 11, 1));
        $role = Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'permissions' => ['*'], 'is_active' => true]);
        $admin = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        $this->withToken($admin->createToken('admin')->plainTextToken);
        foreach (['smp', 'sma'] as $i => $level) {
            TeacherProfile::create([
                'name' => 'Guru '.$level, 'kelompok' => 'test', 'whatsapp' => '0800'.$i,
                'whatsapp_normalized' => '0800'.$i, 'participation_role' => 'main', 'rombels' => [$level],
                'available_nights' => array_keys(TeacherProfile::NIGHTS), 'consented_at' => now(), 'submitted_at' => now(),
            ]);
        }
        $url = '/api/v1/kbm/periods';
        $id = $this->postJson($url, ['from' => '2027-01-04', 'to' => '2027-01-11', 'start_time' => '19:30',
            'excluded_dates' => ['2027-01-08']])->assertOk()->json('data.id');
        $this->postJson($url.'/'.$id.'/publish', ['confirm' => true])->assertOk();
        return TeacherScheduleAssignment::whereHas('session', fn ($q) => $q->whereDate('session_date', '2027-01-04')
            ->where('rombel', 'smp'))->firstOrFail();
    }

    private function payload(): array
    {
        $records = $this->getJson(self::URL.'?month=2027-01')->assertOk()->json('data.records');
        $row = collect($records)->first(fn ($r) => $r['rombel'] === 'smp' && $r['date'] === '2027-01-04');
        return ['lesson' => $row['lesson'], 'version' => $row['version'], 'date' => '2027-01-05',
            'start_time' => '21:00', 'reason' => 'Penyesuaian waktu'];
    }

    public function test_reschedule_is_audited_without_rewriting_the_plan_or_reusing_confirmation(): void
    {
        $main = $this->publish();
        $main->updateQuietly(['confirmation_status' => 'confirmed', 'confirmed_at' => now(), 'h1_whatsapp_sent_at' => now()]);
        $old = $main->confirmation_token_hash;
        $plan = DB::table('kbm_plans')->first();
        $input = $this->payload();
        $result = $this->postJson(self::URL, $input)->assertOk()->assertJsonPath('data.revision', 1)->json('data');
        $this->postJson(self::URL, $input)->assertConflict();
        $this->assertEquals($plan, DB::table('kbm_plans')->first());
        $this->assertDatabaseCount('kbm_session_revisions', 1);
        $main->refresh();
        $this->assertSame('2027-01-05', $main->session->session_date->toDateString());
        $this->assertSame('22:30:00', $main->session->end_time);
        $this->assertTrue($main->is_locked);
        $this->assertSame('pending', $main->confirmation_status);
        $this->assertNull($main->confirmed_at);
        $this->assertNull($main->h1_whatsapp_sent_at);
        $this->assertNotSame($old, $main->confirmation_token_hash);
        $this->assertSame($main->confirmation_token_hash, hash('sha256', Crypt::decryptString($main->confirmation_token_encrypted)));
        $records = $this->getJson(self::URL.'?month=2027-01')->assertOk()->assertJsonMissing(['confirmation_token_hash' => $main->confirmation_token_hash])->json('data.records');
        $row = collect($records)->firstWhere('lesson', $input['lesson']);
        $this->assertSame($result['version'], $row['version']);
        $this->assertSame($input['reason'], $row['history'][0]['reason']);
        $this->postJson(self::URL, ['version' => $row['version'], 'start_time' => '21:30'] + $input)
            ->assertOk()->assertJsonPath('data.revision', 2);
    }

    public function test_calendar_conflicts_eligibility_activity_and_past_are_enforced_under_lock(): void
    {
        $main = $this->publish();
        $input = $this->payload();
        $this->postJson(self::URL, $input + ['teacher' => 'extra'])->assertUnprocessable();
        $this->postJson(self::URL, ['start_time' => '22:30'] + $input)->assertUnprocessable();
        foreach (['2027-02-01', '2027-01-06', '2027-01-08', '2027-01-15'] as $day) {
            $this->postJson(self::URL, ['date' => $day] + $input)->assertConflict();
        }
        $this->postJson(self::URL, ['start_time' => '20:59'] + $input)->assertConflict();
        $main->teacher->update(['available_nights' => ['monday']]);
        $this->postJson(self::URL, $input)->assertConflict();
        $main->teacher->update(['available_nights' => array_keys(TeacherProfile::NIGHTS)]);
        DB::table('kbm_duties')->insert(['teacher_profile_id' => $main->teacher_profile_id, 'guru_id' => 1,
            'lesson_id' => $input['lesson'], 'checked_in' => now()]);
        $this->postJson(self::URL, $input)->assertConflict();
        DB::table('kbm_duties')->where('lesson_id', $input['lesson'])->delete();
        DB::table('kbm_journals')->insert(['lesson_id' => $input['lesson'], 'owner_id' => 1, 'owner_type' => 'user', 'role' => 'guru', 'entry' => 'note']);
        $this->postJson(self::URL, $input)->assertConflict();
        DB::table('kbm_journals')->where('lesson_id', $input['lesson'])->delete();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027, 1, 4)->setTime(19, 30));
        $this->postJson(self::URL, $input)->assertConflict();
        $this->assertDatabaseCount('kbm_session_revisions', 0);
    }

    public function test_guru_cannot_read_or_write_revisions(): void
    {
        $main = $this->publish();
        $input = $this->payload();
        $role = Role::firstOrCreate(['name' => 'guru'], ['display_name' => 'Guru', 'permissions' => [], 'is_active' => true]);
        $guru = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        $main->teacher->update(['user_id' => $guru->id]);
        auth()->forgetGuards();
        $this->withToken($guru->createToken('guru', ['kbm:guru'])->plainTextToken);
        $this->getJson(self::URL.'?month=2027-01')->assertForbidden();
        $this->postJson(self::URL, $input)->assertForbidden();
    }
}
