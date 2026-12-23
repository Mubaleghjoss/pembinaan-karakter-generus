<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\TeacherProfile;
use App\Models\TeacherScheduleSession;
use App\Models\User;
use App\Services\TeacherSchedulePlanner;
use App\Support\ParticipantProfileOptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DeskGuruOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private array $input = [
        'name' => 'Siti', 'kelompok' => ParticipantProfileOptions::PAKULONAN,
        'whatsapp' => '081234567891', 'username' => 'guru.siti', 'password' => 'Sementara-2027!',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        foreach (['guru', 'admin'] as $role) {
            $record = Role::firstOrCreate(['name' => $role], [
                'display_name' => ucfirst($role), 'permissions' => $role === 'admin' ? ['*'] : [], 'is_active' => true,
            ]);
        }
        $this->admin = User::factory()->create(['role_id' => $record->id, 'status' => 'active']);
    }

    private function provision(): TeacherProfile
    {
        $this->actingAs($this->admin)->post(route('desk.guru.store'), $this->input + [
            'role_id' => $this->admin->role_id, 'is_active' => true, 'signature_path' => 'invalid',
            'must_change_password' => false, 'consent' => '1',
        ])->assertRedirect(route('desk.guru.create'))->assertSessionHasNoErrors();
        return TeacherProfile::where('whatsapp_normalized', '6281234567891')->sole();
    }

    public function test_pending_guru_cannot_be_scheduled_even_by_manual_override(): void
    {
        $this->actingAs($this->admin)->get(route('desk.guru.create'))->assertOk()->assertSee('Tambah Guru');
        $profile = $this->provision();
        $this->assertTrue($profile->user->isGuru() && $profile->user->isActive());
        $this->assertTrue($profile->user->must_change_password);
        $this->assertTrue(Hash::check($this->input['password'], $profile->user->password));
        $this->assertNull($profile->signature_path);
        $this->assertNull($profile->consented_at);
        $this->assertNull($profile->submitted_at);
        $this->assertFalse($profile->is_active);
        $profile->update(['is_active' => true, 'participation_role' => 'main']);
        $this->assertFalse(TeacherProfile::eligible()->whereKey($profile->id)->exists());
        $this->assertFalse($profile->canServeRole('main'));
        $this->expectException(ValidationException::class);
        app(TeacherSchedulePlanner::class)->createAssignment(new TeacherScheduleSession(), $profile, 'main');
    }

    public function test_duplicates_do_not_relink_accounts_or_leave_orphans(): void
    {
        $profile = $this->provision();
        $count = User::count();
        foreach ([['username' => 'guru.baru', 'whatsapp' => '+62 812-3456-7891'],
            ['username' => 'GURU.SITI', 'whatsapp' => '081234567892']] as $changes) {
            $this->post(route('desk.guru.store'), $changes + $this->input)->assertSessionHasErrors('username');
        }
        $this->assertSame($count, User::count());
        $this->assertSame($profile->user_id, $profile->fresh()->user_id);
        $this->assertFalse(TeacherProfile::where('whatsapp_normalized', '6281234567892')->exists());
    }

    public function test_only_web_guru_after_password_change_can_sign_once(): void
    {
        $profile = $this->provision();
        $this->post(route('guru.onboard.store'))->assertForbidden();
        auth()->logout();
        $this->post(route('login.post'), ['login' => $this->input['username'], 'password' => $this->input['password']])
            ->assertRedirect(route('guru.password.initial'));
        $this->get(route('guru.password.initial'))->assertOk();
        $this->get(route('guru.onboard'))->assertRedirect(route('guru.password.initial'));
        $this->post(route('desk.guru.store'), $this->input)->assertForbidden();
        $this->put(route('guru.password.initial.update'), [
            'password' => $this->input['password'], 'password_confirmation' => $this->input['password'],
        ])->assertSessionHasErrors('password');
        $this->put(route('guru.password.initial.update'), [
            'password' => 'Pribadi-2027!', 'password_confirmation' => 'Pribadi-2027!',
        ])->assertRedirect(route('guru.dashboard'));
        $this->get(route('guru.dashboard'))->assertRedirect(route('guru.onboard'));
        $this->get(route('guru.onboard'))->assertOk()->assertSee('Lengkapi profil Guru Anda');
        $this->put(route('guru.availability.update'))->assertForbidden();
        $this->post(route('guru.onboard.store'))->assertSessionHasErrors(['consent', 'signature', 'competencies', 'available_nights']);
        $payload = [
            'participation_role' => 'main', 'rombels' => ['smp'], 'competencies' => ['quran'],
            'available_nights' => ['monday'], 'night_priorities' => ['monday' => '1'],
            'monthly_limit' => '2', 'material_readiness' => 'ready', 'backup_contact_preference' => 'ready',
            'consent' => '1', 'signature' => 'invalid',
        ];
        $this->post(route('guru.onboard.store'), $payload)->assertSessionHasErrors('signature');
        $this->assertTrue($profile->fresh()->pendingStatement());
        $image = imagecreatetruecolor(100, 50);
        imagefill($image, 0, 0, 0xffffff);
        imageline($image, 5, 10, 85, 40, 0);
        ob_start();
        imagepng($image);
        $payload['signature'] = 'data:image/png;base64,'.base64_encode(ob_get_clean());
        $this->post(route('guru.onboard.store'), ['user_id' => $this->admin->id] + $payload)->assertSessionHasErrors('user_id');
        $this->post(route('guru.onboard.store'), $payload)->assertRedirect(route('guru.dashboard'));
        $profile->refresh();
        Storage::disk('local')->assertExists($profile->signature_path);
        $this->assertTrue(TeacherProfile::eligible()->whereKey($profile->id)->exists());
        $this->assertSame(['quran'], $profile->competencies);
        $this->post(route('guru.onboard.store'), $payload)->assertForbidden();
    }
}
