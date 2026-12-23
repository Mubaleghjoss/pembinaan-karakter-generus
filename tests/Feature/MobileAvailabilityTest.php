<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Services\KbmPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MobileAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/kbm/availability';

    private function staff(string $name = 'guru'): User
    {
        $role = Role::firstOrCreate(['name' => $name], [
            'display_name' => $name, 'permissions' => ['*'], 'is_active' => true,
        ]);
        $user = User::factory()->create(['role_id' => $role->id, 'status' => 'active', 'must_change_password' => false]);
        if ($name === 'guru') {
            TeacherProfile::create([
                'user_id' => $user->id, 'name' => 'Guru '.$user->id, 'kelompok' => 'test',
                'whatsapp' => '0800', 'whatsapp_normalized' => '0800'.$user->id,
                'participation_role' => 'main', 'rombels' => ['smp'], 'available_nights' => ['monday'],
                'consented_at' => now(), 'submitted_at' => now(), 'is_active' => true,
            ]);
        }
        return $user;
    }

    private function token(string $token): self
    {
        auth()->forgetGuards();
        return $this->withToken($token);
    }

    public function test_only_active_guru_with_kbm_access_can_read_or_write(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->patchJson(self::URL, ['monthly_limit' => 1])->assertUnauthorized();
        $guru = $this->staff();
        $valid = $guru->createToken('guru', ['kbm:guru'])->plainTextToken;
        $deny = function (string $token) {
            $this->token($token)->getJson(self::URL)->assertForbidden();
            $this->token($token)->patchJson(self::URL, ['monthly_limit' => 1])->assertForbidden();
        };
        $deny($this->staff('admin')->createToken('admin')->plainTextToken);
        $deny($guru->createToken('other', ['read'])->plainTextToken);
        // Both password-state transitions revoke existing guru tokens. Check revocation
        // separately from authorization with a persisted token in each state.
        $revoked = function (string $token) {
            $this->token($token)->getJson(self::URL)->assertUnauthorized();
            $this->token($token)->patchJson(self::URL, ['monthly_limit' => 1])->assertUnauthorized();
        };
        $guru->update(['must_change_password' => true]);
        $revoked($valid);
        $restricted = $guru->createToken('guru', ['kbm:guru'])->plainTextToken;
        $deny($restricted);
        $guru->update(['must_change_password' => false]);
        $revoked($restricted);
        $active = $guru->createToken('guru', ['kbm:guru'])->plainTextToken;
        $this->token($active)->getJson(self::URL)->assertOk();
        $guru->teacherProfile()->update(['is_active' => false]);
        $deny($active);
        $this->assertNull($guru->teacherProfile()->firstOrFail()->monthly_limit);
    }

    public function test_partial_edits_are_scoped_and_invalid_keys_fail_atomically(): void
    {
        $guru = $this->staff();
        $other = $this->staff()->teacherProfile;
        $token = $guru->createToken('guru', ['kbm:guru'])->plainTextToken;
        $data = $this->token($token)->getJson(self::URL)->assertOk()->assertJsonPath('role', 'guru')
            ->assertJsonPath('options.competencies.hadith', TeacherProfile::COMPETENCIES['hadith'])->json('data');
        $this->assertEqualsCanonicalizing([
            'participation_role', 'rombels', 'available_nights', 'night_priorities', 'monthly_limit',
            'competencies', 'material_readiness', 'backup_contact_preference', 'constraints',
        ], array_keys($data));
        foreach ([
            ['teacher_profile_id' => $other->id], ['user_id' => $other->user_id], ['is_active' => false],
            ['participation_role' => 'admin'], ['available_nights' => ['sunday']], ['rombels' => ['smp_7']],
            ['competencies' => ['unknown']], ['competencies' => ['quran', 'quran']],
            ['material_readiness' => 'yes'], ['backup_contact_preference' => 'yes'],
            ['night_priorities' => ['sunday' => 1]], ['night_priorities' => ['tuesday' => 2]],
            ['monthly_limit' => 4], ['constraints' => str_repeat('a', 1001)],
        ] as $invalid) {
            $this->token($token)->patchJson(self::URL, $invalid + ['constraints' => 'invalid'])->assertUnprocessable();
        }
        $this->token($token)->patchJson(self::URL, ['competencies' => ['hadith']])->assertOk()
            ->assertJsonPath('data.competencies', ['hadith'])->assertJsonPath('data.constraints', null)
            ->assertJsonPath('data.available_nights', ['monday']);
        $this->assertSame(['hadith'], $guru->teacherProfile()->firstOrFail()->competencies);
        $this->assertSame($other->competencies, $other->fresh()->competencies);
    }

    public function test_night_changes_keep_relative_order_and_clear_obsolete_ranks(): void
    {
        $guru = $this->staff();
        $token = $guru->createToken('guru', ['kbm:guru'])->plainTextToken;
        $guru->teacherProfile->update([
            'available_nights' => ['monday', 'tuesday', 'friday'],
            'night_priorities' => ['monday' => '3', 'tuesday' => '1', 'friday' => '2'],
        ]);
        $this->token($token)->getJson(self::URL)->assertOk()->assertJsonPath('data.night_priorities.monday', 3);
        $this->token($token)->patchJson(self::URL, ['night_priorities' => ['monday' => 1, 'friday' => 1]])
            ->assertUnprocessable();
        $this->token($token)->patchJson(self::URL, ['available_nights' => ['monday', 'friday']])
            ->assertOk()->assertJsonPath('data.night_priorities', ['friday' => 1, 'monday' => 2]);
        $response = $this->token($token)->patchJson(self::URL, ['available_nights' => [], 'night_priorities' => []])
            ->assertOk()->assertJsonPath('data.available_nights', []);
        $this->assertIsObject(json_decode($response->getContent())->data->night_priorities);
        $this->assertSame([], $guru->teacherProfile->fresh()->night_priorities);
    }

    public function test_profile_changes_affect_next_planner_build(): void
    {
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 12, 1));
        $guru = $this->staff();
        $token = $guru->createToken('guru', ['kbm:guru'])->plainTextToken;
        $plan = fn () => array_column(app(KbmPlanner::class)->build([
            'semester' => 2, 'start_time' => '19:30', 'weekdays' => ['friday'],
            'period' => ['from' => '2027-01-01', 'to' => '2027-01-31'],
        ])['sessions'], 'profile');
        $this->assertNotContains($guru->teacherProfile->id, $plan());
        $input = [
            'participation_role' => 'main_backup', 'rombels' => ['sma'],
            'available_nights' => ['monday', 'friday'], 'night_priorities' => ['friday' => 1, 'monday' => 3],
            'monthly_limit' => 1, 'competencies' => ['quran', 'practice'], 'material_readiness' => 'ready',
            'backup_contact_preference' => 'one_day_notice', 'constraints' => '  Setelah magrib  ',
        ];
        $this->token($token)->patchJson(self::URL, $input)->assertOk()
            ->assertJsonPath('data.night_priorities.monday', 2)->assertJsonPath('data.constraints', 'Setelah magrib');
        $this->assertSame([$guru->teacherProfile->id], array_values(array_filter($plan())));
        $this->token($token)->patchJson(self::URL, ['participation_role' => 'unavailable', 'monthly_limit' => null])
            ->assertOk()->assertJsonPath('data.monthly_limit', null);
        $this->assertNotContains($guru->teacherProfile->id, $plan());
    }
}
