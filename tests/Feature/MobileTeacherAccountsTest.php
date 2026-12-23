<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\TeacherAvailabilityInvite;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Support\ParticipantProfileOptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MobileTeacherAccountsTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/admin/teacher-profiles';

    private function staff(string $role, string $username): User
    {
        $record = Role::firstOrCreate(['name' => $role], ['display_name' => $role, 'is_active' => true]);
        return User::factory()->create([
            'role_id' => $record->id, 'username' => $username, 'name' => 'Person '.$username, 'status' => 'active',
        ]);
    }

    private function login(): User
    {
        $admin = $this->staff(User::ROLE_ADMIN, 'admin.mobile');
        $this->withToken($admin->createToken('auth-token')->plainTextToken);
        return $admin;
    }

    private function profile(?User $user = null, string $phone = '081234567890'): TeacherProfile
    {
        return TeacherProfile::create([
            'user_id' => $user?->id, 'name' => 'Ahmad Fulan', 'kelompok' => ParticipantProfileOptions::SAWAH_DALAM_1,
            'whatsapp' => $phone, 'whatsapp_normalized' => '62'.substr($phone, 1), 'participation_role' => 'main',
            'consented_at' => now(), 'submitted_at' => now(), 'is_active' => true,
        ]);
    }

    public function test_requires_persisted_active_admin_staff_token(): void
    {
        $this->getJson(self::PATH)->assertUnauthorized();
        $admin = $this->staff(User::ROLE_ADMIN, 'admin.mobile');
        $inactive = $this->staff(User::ROLE_ADMIN, 'admin.disabled');
        $inactive->update(['status' => 'inactive']);
        foreach ([$inactive->createToken('disabled'), $this->staff(User::ROLE_TEACHER, 'pamong')->createToken('staff'),
            $admin->createToken('limited', ['siswa'])] as $token) {
            $this->app['auth']->forgetGuards();
            $this->withToken($token->plainTextToken)->getJson(self::PATH)->assertForbidden();
            $this->postJson(self::PATH, [])->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin, 'web')->getJson(self::PATH)->assertForbidden();
    }

    public function test_search_is_profile_first_and_does_not_expose_non_guru_account_details(): void
    {
        $admin = $this->login();
        $profile = $this->profile();
        $this->profile($admin, '081234567891');
        $this->getJson(self::PATH.'?search=Ahmad')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.1.linked', true)->assertJsonPath('data.1.guru', null)->assertDontSee('admin.mobile');
        $this->getJson(self::PATH.'?status=unlinked&search=62812')->assertExactJson([
            'data' => [['id' => $profile->id, 'name' => 'Ahmad Fulan', 'kelompok' => $profile->kelompok,
                'whatsapp' => '6281234567890', 'is_active' => true, 'linked' => false, 'guru' => null]],
            'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 1],
        ]);
    }

    public function test_creation_is_one_time_and_does_not_replace_an_existing_identity(): void
    {
        $this->login();
        $other = $this->staff(User::ROLE_TEACHER, 'guru.ahmad.fulan');
        $this->staff(User::ROLE_GURU, 'old.guru');
        $profile = $this->profile();
        $payload = ['action' => 'create', 'teacher_profile_id' => $profile->id];
        $this->postJson(self::PATH, $payload + ['role_id' => $other->role_id])->assertUnprocessable();
        $response = $this->postJson(self::PATH, $payload)->assertCreated()
            ->assertJsonPath('data.profile.guru.username', 'guru.ahmad.fulan.2');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $guru = $profile->fresh()->user;
        $this->assertTrue($guru->isGuru() && $guru->must_change_password);
        $this->assertSame('6281234567890', $guru->phone);
        $this->assertNull($guru->plain_password);
        $this->assertTrue(Hash::check($response->json('data.initial_password'), $guru->password));
        $this->postJson(self::PATH, $payload)->assertConflict()->assertDontSee('initial_password');
        $this->getJson(self::PATH.'?search=guru.ahmad')->assertJsonPath('data.0.guru.id', $guru->id)->assertDontSee('initial_password');
        $this->assertSame($other->password, $other->fresh()->password);
    }

    public function test_link_requires_free_guru_and_current_username_and_never_changes_credentials(): void
    {
        $admin = $this->login();
        $guru = $this->staff(User::ROLE_GURU, 'guru.free');
        $guru->createToken('keep', ['kbm:guru']);
        $profile = $this->profile();
        $payload = ['action' => 'link', 'teacher_profile_id' => $profile->id, 'user_id' => $guru->id, 'current_username' => $guru->username];
        $this->getJson(self::PATH.'?status=linkable')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $guru->id);
        $this->postJson(self::PATH, ['user_id' => $admin->id, 'current_username' => $admin->username] + $payload)->assertNotFound();
        $this->postJson(self::PATH, ['current_username' => 'stale'] + $payload)->assertConflict();
        $this->postJson(self::PATH, $payload)->assertOk()->assertJsonPath('data.profile.guru.id', $guru->id)->assertDontSee('initial_password');
        $this->getJson(self::PATH.'?status=linkable')->assertJsonPath('meta.total', 0);
        $next = $this->profile(null, '081234567891');
        $this->postJson(self::PATH, ['teacher_profile_id' => $next->id] + $payload)->assertConflict();
        $this->assertNull($next->fresh()->user_id);
        $this->assertSame($guru->password, $guru->fresh()->password);
        $this->assertSame(1, $guru->tokens()->count());
    }

    public function test_signed_registration_rolls_back_quota_profile_and_file_on_login_collision(): void
    {
        Storage::fake('local');
        $this->login();
        $this->staff(User::ROLE_GURU, 'existing.guru');
        $this->staff(User::ROLE_TEACHER, '6281234567890');
        $invite = TeacherAvailabilityInvite::create(['label' => 'Mobile', 'token_hash' => hash('sha256', 'GURU2026'),
            'max_uses' => 1, 'used_count' => 0, 'is_active' => true]);
        $payload = [
            'action' => 'register', 'access_code' => 'GURU2026', 'name' => 'Ahmad Fulan',
            'kelompok' => ParticipantProfileOptions::SAWAH_DALAM_1, 'whatsapp' => '0812-3456-7890',
            'participation_role' => 'main', 'rombels' => ['smp'], 'available_nights' => ['friday', 'monday'],
            'monthly_limit' => 2, 'competencies' => ['quran'], 'material_readiness' => 'ready',
            'backup_contact_preference' => 'ready', 'consent' => true,
            'signature' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
        ];
        $this->postJson(self::PATH, ['consent' => false] + $payload)->assertJsonValidationErrors('consent');
        $this->postJson(self::PATH, $payload)->assertConflict();
        $this->assertSame(0, $invite->fresh()->used_count);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('teacher_profiles', 0);
        $payload['whatsapp'] = '0812-3456-7891';
        $this->postJson(self::PATH, $payload)->assertCreated()->assertJsonPath('data.profile.linked', true)
            ->assertJsonStructure(['data' => ['initial_password']])->assertDontSee('GURU2026')->assertDontSee('signature');
        $profile = TeacherProfile::sole();
        Storage::disk('local')->assertExists($profile->signature_path);
        $this->assertSame(1, $profile->night_priorities['friday']);
        $this->assertSame(1, $invite->fresh()->used_count);
        $this->postJson(self::PATH, $payload)->assertJsonValidationErrors('access_code');
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }
}
