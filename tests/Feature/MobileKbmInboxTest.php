<?php

namespace Tests\Feature;

use App\Models\PamongSiswa;
use App\Models\Role;
use App\Models\Siswa;
use App\Models\TeacherProfile;
use App\Models\TeacherSchedulePeriod;
use App\Models\User;
use App\Services\TeacherSchedulePlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MobileKbmInboxTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/kbm/inbox';
    private User $admin;
    private TeacherSchedulePeriod $period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2027-01-01 09:00');
        $this->admin = $this->staff('admin');
        $this->period = TeacherSchedulePeriod::create(['month' => '2027-01-01', 'status' => 'published',
            'created_by' => $this->admin->id, 'published_by' => $this->admin->id, 'published_at' => now()]);
    }

    private function at(string $time): void
    {
        $this->travelTo(\Carbon\Carbon::parse($time, 'Asia/Jakarta'));
    }

    private function staff(string $name): User
    {
        $role = Role::firstOrCreate(['name' => $name], ['display_name' => $name, 'permissions' => ['*'], 'is_active' => true]);
        return User::factory()->create(['role_id' => $role->id, 'status' => 'active', 'must_change_password' => false]);
    }

    private function login(User|Siswa $actor, string $ability = '*'): self
    {
        auth()->forgetGuards();
        return $this->withToken($actor->createToken('mobile', [$ability])->plainTextToken);
    }

    private function lesson(string $name, string $group, string $date = '2027-01-04'): array
    {
        $user = $this->staff('guru');
        $teacher = TeacherProfile::create(['user_id' => $user->id, 'name' => 'Private', 'public_name' => $name,
            'kelompok' => 'test', 'whatsapp' => '0800', 'whatsapp_normalized' => '0800'.$user->id,
            'participation_role' => 'main_backup', 'rombels' => ['smp'], 'available_nights' => ['monday'],
            'competencies' => ['quran'], 'monthly_limit' => 2, 'consented_at' => now(), 'submitted_at' => now(), 'is_active' => true]);
        $session = $this->period->sessions()->create(['session_date' => $date, 'status' => 'scheduled',
            'start_time' => '19:30', 'end_time' => '21:00', 'rombel' => $group]);
        $slot = app(TeacherSchedulePlanner::class)->createAssignment($session, $teacher, 'main');
        $plan = (string) Str::uuid();
        $id = (string) Str::uuid();
        DB::table('kbm_plans')->insert(['id' => $plan, 'settings' => '{}', 'snapshot' => '{}', 'created_by' => $this->admin->id]);
        DB::table('kbm_lessons')->insert(['id' => $id, 'session_id' => $session->id, 'plan_id' => $plan, 'targets' => '[]']);
        return [$user, $id, $slot];
    }

    public function test_calendar_scopes_and_jakarta_boundaries(): void
    {
        $this->lesson('Satu', 'k7');
        $this->lesson('Dua', 'k8');
        $child = Siswa::factory()->create(['school_grade' => 'smp_7']);
        $this->login($child, 'siswa');
        foreach (['01 00:01' => 'h_minus_3', '03 09:00' => 'h_minus_1', '04 17:29' => 'today',
            '04 17:30' => 'two_hours', '04 19:30' => 'ongoing', '04 21:00' => 'journal', '05 00:01' => 'h_plus_1'] as $time => $kind) {
            $this->at('2027-01-'.$time);
            $this->getJson(self::API.'?school_grade=smp_8')->assertOk()->assertJsonPath('role', 'siswa')
                ->assertJsonCount(1, 'data.reminders')->assertJsonPath('data.reminders.0.kind', $kind)
                ->assertJsonPath('data.reminders.0.rombel', 'k7')->assertJsonMissingPath('data.teachers')->assertDontSee('k8');
        }
        $this->login($child, 'ortu')->getJson(self::API)->assertOk()->assertJsonCount(0, 'data.reminders');
        $this->at('2027-01-03 09:00');
        $this->getJson(self::API)->assertJsonPath('role', 'ortu')->assertJsonCount(1, 'data.reminders')->assertDontSee('k8');
        $pamong = $this->staff(User::ROLE_TEACHER);
        $this->login($pamong)->getJson(self::API)->assertOk()->assertJsonCount(0, 'data.reminders');
        PamongSiswa::create(['pamong_id' => $pamong->id, 'siswa_id' => $child->id]);
        $this->getJson(self::API)->assertJsonPath('role', 'teacher')->assertJsonCount(1, 'data.reminders')->assertDontSee('k8');
        $this->period->update(['status' => 'draft']);
        $this->getJson(self::API)->assertJsonCount(0, 'data.reminders');
        $this->login($child)->getJson(self::API)->assertForbidden();
    }

    public function test_last_day_appointments_match_calendar_and_monitor_for_assigned_guru_only(): void
    {
        [$guru, , $own] = $this->lesson('Satu', 'k7-10', '2027-01-31');
        [, , $other] = $this->lesson('Dua', 'k8', '2027-01-31');
        $this->at('2027-01-28 00:01');
        $this->login($guru, 'kbm:guru')->getJson('/api/v1/calendar/events?start=2027-01-31&end=2027-01-31')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.details.rombel', 'k7-10');
        $url = self::API.'?month=2027-01&teacher_profile_id='.$other->teacher_profile_id;
        $this->getJson($url)->assertOk()->assertJsonPath('data.totals.assigned', 1)
            ->assertJsonCount(1, 'data.reminders')->assertJsonPath('data.reminders.0.kind', 'h_minus_3')
            ->assertJsonPath('data.reminders.0.rombel', 'k7-10')->assertDontSee('k8');
        $this->at('2027-01-31 21:00');
        $this->getJson($url)->assertOk()->assertJsonPath('data.totals.overdue', 1)
            ->assertJsonCount(1, 'data.reminders')->assertJsonPath('data.reminders.0.kind', 'journal');
        $own->update(['confirmation_status' => 'declined']);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data.reminders')->assertJsonPath('data.totals.assigned', 0);
    }

    public function test_activity_reminders_honor_audience_grade_and_cancellation(): void
    {
        $url = '/api/v1/kbm/activities';
        $id = $this->login($this->admin)->postJson($url, ['type' => 'extra_activity', 'title' => 'Forum wali',
            'location' => 'Aula', 'date' => '2027-01-02', 'start_time' => '09:00', 'end_time' => '10:00',
            'grade' => 'smp_7', 'audiences' => ['ortu']])->assertOk()->json('data.id');
        $child = Siswa::factory()->create(['school_grade' => 'smp_7']);
        $this->login($child, 'siswa')->getJson(self::API)->assertDontSee('Forum wali');
        $this->login($child, 'ortu')->getJson(self::API)->assertJsonPath('data.reminders.0.title', 'Forum wali')
            ->assertJsonPath('data.reminders.0.location', 'Aula')->assertDontSee('audiences');
        $this->login(Siswa::factory()->create(['school_grade' => 'smp_8']), 'ortu')->getJson(self::API)->assertDontSee('Forum wali');
        $this->login($this->admin)->patchJson($url.'/'.$id, ['revision' => 1, 'cancel' => true])->assertOk();
        $this->login($child, 'ortu')->getJson(self::API)->assertJsonCount(0, 'data.reminders');
    }

    public function test_monitor_scopes_assignments_duties_journals_and_replacements(): void
    {
        [$guru, $lesson, $slot] = $this->lesson('Satu', 'k7');
        $slot->update(['confirmation_status' => 'confirmed']);
        [$other, $otherLesson] = $this->lesson('Dua', 'k8');
        [, , $declined] = $this->lesson('Tiga', 'k9', '2027-01-06');
        $declined->update(['confirmation_status' => 'declined', 'confirmation_note' => 'Private']);
        $this->at('2027-01-05 00:05');
        DB::table('kbm_duties')->insert(['lesson_id' => $lesson, 'teacher_profile_id' => $slot->teacher_profile_id,
            'guru_id' => $guru->id, 'checked_in' => '2027-01-04 19:30:00', 'checked_out' => '2027-01-04 21:00:00']);
        $entry = ['owner_type' => 'user', 'role' => 'guru', 'entry' => 'Private'];
        DB::table('kbm_journals')->insert(['lesson_id' => $otherLesson, 'owner_id' => $other->id] + $entry);
        $this->login($this->admin)->getJson(self::API.'?month=2027-01')->assertOk()->assertJsonCount(2, 'data.teachers')
            ->assertJsonPath('data.totals.assigned', 2)->assertJsonPath('data.totals.attended', 1)
            ->assertJsonPath('data.totals.confirmed', 1)->assertJsonPath('data.totals.pending', 1)
            ->assertJsonPath('data.totals.journals', 1)->assertJsonPath('data.overdue.0.name', 'Satu')
            ->assertJsonPath('data.replacements.0.name', 'Tiga')->assertDontSee('Private');
        $this->getJson(self::API.'?month=2027-02')->assertJsonCount(0, 'data.teachers');
        $this->getJson(self::API.'?month=bad')->assertUnprocessable();
        $this->login($guru, 'kbm:guru')->getJson(self::API.'?teacher_profile_id='.$declined->teacher_profile_id)
            ->assertOk()->assertJsonCount(1, 'data.teachers')->assertJsonPath('data.totals.checked_out', 1)
            ->assertJsonMissingPath('data.replacements')->assertJsonPath('data.reminders.0.kind', 'h_plus_1')
            ->assertDontSee('Dua')->assertDontSee('Tiga')->assertDontSee('Private');
        DB::table('kbm_journals')->insert(['lesson_id' => $lesson, 'owner_id' => $guru->id] + $entry);
        $this->getJson(self::API)->assertJsonPath('data.totals.journals', 1)->assertJsonCount(0, 'data.overdue')
            ->assertJsonCount(0, 'data.reminders')->assertDontSee('Private');
        $this->login($guru, 'siswa')->getJson(self::API)->assertForbidden();
    }
}
