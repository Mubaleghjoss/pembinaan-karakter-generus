<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\TeacherProfile;
use App\Models\TeacherScheduleAssignment;
use App\Models\TeacherSchedulePeriod;
use App\Models\User;
use App\Services\KbmGroups;
use App\Services\TeacherSchedulePlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MobileDutyTest extends TestCase
{
    use RefreshDatabase;

    private const EXPECTED = ['expected_date' => '2026-12-07', 'expected_start_time' => '19:30'];
    private const QUEUE = '/api/v1/kbm/replacements';
    private const PERSONAL = '/api/v1/kbm/sessions?month=2026-12';
    private User $admin;
    private TeacherProfile $original;
    private TeacherProfile $candidate;
    private TeacherScheduleAssignment $slot;
    private string $response;
    private array $post;

    private function account(string $name): User
    {
        $role = Role::firstOrCreate(['name' => $name], ['display_name' => $name, 'permissions' => ['*'], 'is_active' => true]);
        return User::factory()->create(['role_id' => $role->id, 'status' => 'active', 'must_change_password' => false]);
    }

    private function guru(string $name): TeacherProfile
    {
        $user = $this->account('guru');
        return TeacherProfile::create(['user_id' => $user->id, 'name' => $name.' Private', 'public_name' => $name,
            'kelompok' => 'test', 'whatsapp' => '0800', 'whatsapp_normalized' => '0800'.$user->id,
            'participation_role' => 'main_backup', 'rombels' => ['smp'], 'available_nights' => ['monday'],
            'competencies' => ['quran'], 'monthly_limit' => 2, 'consented_at' => now(), 'submitted_at' => now(), 'is_active' => true]);
    }

    private function login(User $user): self
    {
        auth()->forgetGuards();
        return $this->withToken($user->createToken('test', $user->isGuru() ? ['kbm:guru'] : ['*'])->plainTextToken);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 12, 1)->startOfDay());
        $this->admin = $this->account('admin');
        $this->original = $this->guru('Awal');
        $this->candidate = $this->guru('Baru');
        $period = TeacherSchedulePeriod::create(['month' => '2026-12-01', 'status' => 'published',
            'created_by' => $this->admin->id, 'published_by' => $this->admin->id, 'published_at' => now()]);
        $session = $period->sessions()->create(['session_date' => '2026-12-07', 'status' => 'scheduled',
            'start_time' => '19:30', 'end_time' => '21:00', 'rombel' => 'smp']);
        $this->slot = app(TeacherSchedulePlanner::class)->createAssignment($session, $this->original, 'main');
        $this->response = '/api/v1/kbm/assignments/'.$this->slot->id.'/response';
        $this->post = ['assignment_id' => $this->slot->id, 'teacher' => KbmGroups::teacherKey($this->candidate->id)];
    }

    public function test_decline_replace_and_reconfirm_keep_calendar_and_history(): void
    {
        $this->login($this->original->user)->getJson(self::PERSONAL)->assertOk()
            ->assertJsonPath('data.0.assignment_id', $this->slot->id)->assertJsonPath('data.0.confirmation_status', 'pending');
        $this->getJson('/api/v1/kbm/schedule?month=2026-12')->assertOk()->assertJsonMissingPath('data.0.assignment_id')
            ->assertJsonMissingPath('data.0.confirmation_status')
            ->assertJsonMissingPath('data.0.expected_date')->assertJsonMissingPath('data.0.expected_start_time');
        $this->getJson('/api/v1/kbm/sessions?month=2026-11')->assertUnprocessable();
        $this->putJson($this->response, self::EXPECTED + ['available' => false, 'reason' => ' '])->assertUnprocessable();
        $this->putJson($this->response, self::EXPECTED + ['available' => true])->assertOk()->assertJsonPath('data.confirmation_status', 'confirmed');
        foreach ([1, 2] as $attempt) {
            $this->putJson($this->response, self::EXPECTED + ['available' => false, 'reason' => 'Sakit'])->assertOk()
                ->assertJsonPath('data.confirmation_status', 'declined');
        }
        $this->assertDatabaseCount('teacher_schedule_requests', 1);
        $this->login($this->admin)->getJson(self::QUEUE.'?month=2027-01')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::QUEUE.'?month=2026-12')->assertOk()->assertJsonPath('data.0.reason', 'Sakit')
            ->assertJsonPath('data.0.choices.0.teacher', $this->post['teacher'])->assertDontSee('Private')->assertDontSee('username');
        $this->postJson(self::QUEUE, $this->post)->assertOk()->assertJsonPath('data.confirmation_status', 'pending');
        $this->postJson(self::QUEUE, $this->post)->assertStatus(409);
        $this->getJson(self::PERSONAL)->assertOk()->assertJsonMissingPath('data.0.assignment_id');
        $this->assertDatabaseHas('teacher_schedule_requests', ['assignment_id' => $this->slot->id, 'reason' => 'Sakit',
            'status' => 'approved', 'resolved_by' => $this->admin->id, 'teacher_profile_id' => $this->original->id]);
        $this->assertNotSame($this->slot->confirmation_token_hash, $this->slot->fresh()->confirmation_token_hash);
        $this->login($this->original->user)->getJson(self::PERSONAL)->assertJsonCount(0, 'data');
        $this->putJson($this->response, self::EXPECTED + ['available' => true])->assertNotFound();
        $this->login($this->candidate->user)->getJson(self::PERSONAL)->assertOk()->assertJsonPath('data.0.teacher', 'Baru')
            ->assertJsonPath('data.0.confirmation_status', 'pending')->assertDontSee('Sakit')->assertDontSee('username');
        $this->putJson($this->response, self::EXPECTED + ['available' => true, 'reason' => null])->assertOk()->assertJsonPath('data.confirmation_status', 'confirmed');
    }

    public function test_response_requires_the_displayed_schedule_and_rechecks_it_before_writes_and_retries(): void
    {
        $row = $this->login($this->original->user)->getJson(self::PERSONAL)->assertOk()->json('data.0');
        $expected = ['expected_date' => $row['expected_date'], 'expected_start_time' => $row['expected_start_time']];
        $this->assertSame(self::EXPECTED, $expected);
        $this->assertSame($row['date'], $expected['expected_date']);
        $this->assertSame($row['start_time'], $expected['expected_start_time']);
        $this->putJson($this->response, ['available' => true])->assertUnprocessable()
            ->assertJsonValidationErrors(['expected_date', 'expected_start_time']);
        $this->putJson($this->response, ['available' => false, 'reason' => 'Sakit',
            'expected_date' => '2026-02-30', 'expected_start_time' => '24:00'])->assertUnprocessable()
            ->assertJsonValidationErrors(['expected_date', 'expected_start_time']);

        $session = $this->slot->session;
        $session->update(['session_date' => '2026-12-14']);
        $this->putJson($this->response, $expected + ['available' => true])->assertStatus(409);
        $this->assertSame('pending', $this->slot->fresh()->confirmation_status);
        $session->update(['session_date' => '2026-12-07', 'start_time' => '19:30:00']);
        $this->putJson($this->response, $expected + ['available' => true])->assertOk();
        $session->update(['start_time' => '20:00:00']);
        $this->putJson($this->response, $expected + ['available' => true])->assertStatus(409);
        $this->putJson($this->response, $expected + ['available' => false, 'reason' => 'Sakit'])->assertStatus(409);
        $this->assertSame('confirmed', $this->slot->fresh()->confirmation_status);
        $this->assertDatabaseCount('teacher_schedule_requests', 0);
    }

    public function test_role_ownership_and_publication_are_enforced(): void
    {
        $this->login($this->admin)->putJson($this->response, self::EXPECTED + ['available' => true])->assertForbidden();
        $this->postJson(self::QUEUE, $this->post)->assertStatus(409);
        $this->login($this->candidate->user)->putJson($this->response, self::EXPECTED + ['available' => true])->assertNotFound();
        $this->getJson(self::QUEUE)->assertForbidden();
        $this->postJson(self::QUEUE, $this->post)->assertForbidden();
        $this->slot->session->period->update(['status' => 'draft']);
        $this->login($this->original->user)->putJson($this->response, self::EXPECTED + ['available' => true])->assertNotFound();
        $this->original->update(['is_active' => false]);
        // Exercise both the locked recheck with a cached relation and a fresh guard.
        $this->putJson($this->response, self::EXPECTED + ['available' => true])->assertForbidden();
        auth()->forgetGuards();
        $this->putJson($this->response, self::EXPECTED + ['available' => true])->assertForbidden();
        $this->assertSame('pending', $this->slot->fresh()->confirmation_status);
    }

    public function test_stale_choices_are_rechecked_under_lock_for_legacy_declines(): void
    {
        $this->slot->update(['confirmation_status' => 'declined']);
        $this->login($this->admin)->getJson(self::QUEUE)->assertOk()->assertJsonCount(1, 'data.0.choices');
        $other = $this->slot->session->replicate();
        $other->rombel = 'sma';
        $other->save();
        app(TeacherSchedulePlanner::class)->createAssignment($other, $this->candidate, 'backup');
        $this->postJson(self::QUEUE, $this->post)->assertStatus(409);
        $other->update(['start_time' => '21:00', 'end_time' => '22:00']);
        $this->candidate->update(['monthly_limit' => 1]);
        $this->postJson(self::QUEUE, $this->post)->assertStatus(409);
        $this->assertDatabaseCount('teacher_schedule_requests', 0);
        $this->candidate->update(['monthly_limit' => 2]);
        $this->postJson(self::QUEUE, $this->post)->assertOk();
    }

    public function test_journal_blocks_decline_and_replacement(): void
    {
        $plan = (string) Str::uuid();
        $lesson = (string) Str::uuid();
        DB::table('kbm_plans')->insert(['id' => $plan, 'settings' => '{}', 'snapshot' => '{}', 'created_by' => $this->admin->id]);
        DB::table('kbm_lessons')->insert(['id' => $lesson, 'session_id' => $this->slot->session_id, 'plan_id' => $plan, 'targets' => '[]']);
        DB::table('kbm_journals')->insert(['lesson_id' => $lesson, 'owner_type' => 'user', 'owner_id' => $this->original->user_id,
            'role' => 'guru', 'entry' => 'preserved']);
        $this->login($this->original->user)->putJson($this->response, self::EXPECTED + ['available' => false, 'reason' => 'Sakit'])->assertStatus(409);
        $this->slot->update(['confirmation_status' => 'declined']);
        $this->login($this->admin)->postJson(self::QUEUE, $this->post)->assertStatus(409);
        $this->assertSame('preserved', DB::table('kbm_journals')->value('entry'));
        $this->assertSame($this->original->id, $this->slot->fresh()->teacher_profile_id);
    }
}
