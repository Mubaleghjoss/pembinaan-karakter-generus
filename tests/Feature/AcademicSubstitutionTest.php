<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\ScheduleReminder;
use App\Models\TeacherProfile;
use App\Models\TeacherSchedulePeriod;
use App\Models\TeacherScheduleRequest;
use App\Models\TeacherScheduleSession;
use App\Models\User;
use App\Services\AcademicSubstitution;
use App\Services\TeacherSchedulePlanner;
use App\Support\ParticipantProfileOptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AcademicSubstitutionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private TeacherProfile $original;
    private TeacherProfile $candidate;
    private TeacherScheduleRequest $item;
    private TeacherScheduleSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2027, 1, 1)->startOfDay());
        $this->admin = $this->account(User::ROLE_ADMIN);
        $this->original = $this->profile('Pemohon', '6281234567801');
        $this->candidate = $this->profile('Pengganti', '6281234567802');
        $period = TeacherSchedulePeriod::create(['month' => '2027-01-01', 'status' => 'published',
            'created_by' => $this->admin->id, 'published_by' => $this->admin->id, 'published_at' => now()]);
        $this->session = $period->sessions()->create(['session_date' => '2027-01-04', 'rombel' => 'smp',
            'start_time' => '19:30', 'end_time' => '21:00', 'status' => 'scheduled', 'location' => 'Kelas A']);
        $slot = app(TeacherSchedulePlanner::class)->createAssignment($this->session, $this->original, 'main');
        $slot->update(['confirmation_status' => 'declined', 'confirmation_note' => 'Rahasia pemohon', 'confirmed_at' => now()]);
        $this->item = $slot->requests()->create(['teacher_profile_id' => $this->original->id,
            'request_type' => 'unable', 'reason' => 'Rahasia pemohon', 'status' => 'pending']);
    }

    public function test_admin_can_apply_once_without_exposing_the_previous_request_to_guru(): void
    {
        $url = route('academic.substitutions');
        $apply = route('academic.substitutions.apply', $this->item);
        $data = ['teacher_profile_id' => $this->candidate->id];
        $slot = $this->item->assignment;
        $originalSession = $this->session->fresh()->getAttributes();
        $this->actingAs($this->candidate->user)->get($url)
            ->assertRedirect(route('guru.dashboard'))->assertDontSee('Rahasia pemohon');
        $this->postJson($apply, $data)->assertForbidden();
        $this->actingAs($this->admin)->get($url)->assertOk()->assertSee('Rahasia pemohon')
            ->assertSee($apply)->assertSee(route('teacher-planning.requests.status', $this->item));
        $this->post($apply, $data)->assertRedirect($url);
        $this->post($apply, $data)->assertStatus(409);
        $this->assertSame($originalSession, $this->session->fresh()->getAttributes());
        $this->assertDatabaseHas('teacher_schedule_requests', ['id' => $this->item->id, 'status' => 'approved',
            'resolved_by' => $this->admin->id, 'teacher_profile_id' => $this->original->id]);
        $this->assertDatabaseHas('teacher_schedule_assignments', ['id' => $slot->id, 'role' => 'main',
            'teacher_profile_id' => $this->candidate->id, 'confirmation_status' => 'pending', 'confirmation_note' => null]);
        $this->assertNotSame($slot->confirmation_token_hash, $slot->fresh()->confirmation_token_hash);
        $this->get($url)->assertOk()->assertSee('Disetujui')->assertSee('Pengganti: Pengganti');
        $this->actingAs($this->candidate->user)->get(route('guru.schedule.show', $slot))
            ->assertOk()->assertDontSee('Rahasia pemohon');
        $this->actingAs($this->original->user)->get(route('guru.schedule.show', $slot))->assertNotFound();
    }

    public function test_existing_rejection_goes_to_history_and_cannot_be_applied(): void
    {
        $this->actingAs($this->admin)->patch(route('teacher-planning.requests.status', $this->item),
            ['status' => 'rejected', 'admin_note' => 'Belum dapat diganti'])->assertRedirect();
        $this->get(route('academic.substitutions'))->assertOk()->assertSee('Ditolak')->assertSee('Belum dapat diganti');
        $this->post(route('academic.substitutions.apply', $this->item), ['teacher_profile_id' => $this->candidate->id])->assertStatus(409);
        $this->assertSame($this->original->id, $this->item->assignment->teacher_profile_id);
    }

    public function test_recommendations_filter_skills_availability_role_overlap_and_quota(): void
    {
        $choices = fn () => app(AcademicSubstitution::class)->recommend($this->item)->keys()->all();
        $this->assertSame([$this->candidate->id], $choices());
        foreach (['is_active' => false, 'available_nights' => ['friday'], 'rombels' => ['sma'],
            'competencies' => ['practice'], 'participation_role' => 'backup'] as $field => $value) {
            $old = $this->candidate->$field;
            $this->candidate->update([$field => $value]);
            $this->assertSame([], $choices(), $field);
            $this->candidate->update([$field => $old]);
        }
        $other = $this->session->replicate();
        $other->rombel = 'sma';
        $other->save();
        app(TeacherSchedulePlanner::class)->createAssignment($other, $this->candidate, 'backup');
        $this->assertSame([], $choices());
        $other->update(['start_time' => '21:00', 'end_time' => '22:00']);
        $this->assertSame([$this->candidate->id], $choices());
        $this->candidate->update(['monthly_limit' => 1]);
        $this->assertSame([], $choices());
    }

    public function test_apply_rechecks_rpp_conflict_and_start_time_without_changing_rpp(): void
    {
        $event = ScheduleReminder::create(['title' => 'RPP', 'created_by' => $this->admin->id,
            'start_date' => '2027-01-04', 'start_time' => '19:00', 'end_time' => '19:31', 'target_audience' => 'all',
            'is_active' => true, 'source_type' => 'materi_rpp', 'source_payload' => ['teacher_user_id' => $this->candidate->user_id]]);
        $snapshot = $event->fresh()->getAttributes();
        $apply = route('academic.substitutions.apply', $this->item);
        $data = ['teacher_profile_id' => $this->candidate->id];
        $this->actingAs($this->admin)->post($apply, $data)->assertStatus(409);
        $this->assertSame($snapshot, $event->fresh()->getAttributes());
        $event->update(['end_time' => '19:30']);
        $this->travelTo(now('Asia/Jakarta')->setDate(2027, 1, 4)->setTime(19, 30));
        $this->post($apply, $data)->assertStatus(409);
        $this->assertSame('pending', $this->item->fresh()->status);
    }

    private function account(string $name): User
    {
        $role = Role::firstOrCreate(['name' => $name], ['display_name' => $name, 'is_active' => true,
            'permissions' => $name === User::ROLE_ADMIN ? ['*'] : []]);
        return User::factory()->create(['role_id' => $role->id, 'status' => 'active',
            'must_change_password' => false, 'password_changed_at' => now()]);
    }

    private function profile(string $name, string $phone): TeacherProfile
    {
        return TeacherProfile::create(['user_id' => $this->account(User::ROLE_GURU)->id, 'name' => $name,
            'public_name' => $name, 'kelompok' => ParticipantProfileOptions::SAWAH_DALAM_1,
            'whatsapp' => $phone, 'whatsapp_normalized' => $phone, 'participation_role' => TeacherProfile::ROLE_BOTH,
            'rombels' => ['smp'], 'available_nights' => ['monday'], 'night_priorities' => ['monday' => 1],
            'monthly_limit' => 2, 'competencies' => ['quran'], 'material_readiness' => 'ready',
            'backup_contact_preference' => 'ready', 'consent_version' => 'v1', 'consented_at' => now(),
            'submitted_at' => now(), 'is_active' => true]);
    }
}
