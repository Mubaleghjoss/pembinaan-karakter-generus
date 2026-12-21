<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\TeacherAvailabilityInvite;
use App\Models\TeacherProfile;
use App\Models\TeacherSchedulePeriod;
use App\Models\TeacherScheduleSession;
use App\Models\TeacherScheduleTemplate;
use App\Models\User;
use App\Services\TeacherSchedulePlanner;
use App\Support\ParticipantProfileOptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TeacherPlanningFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_private_teacher_form_requires_code_and_stores_normalized_profile(): void
    {
        TeacherAvailabilityInvite::create([
            'label' => 'Pendataan Guru',
            'token_hash' => hash('sha256', 'GURU2026'),
            'max_uses' => 100,
            'used_count' => 0,
            'expires_at' => now()->addDays(30),
            'is_active' => true,
        ]);

        $this->get('/pendataanguru')
            ->assertOk()
            ->assertSee('Kode Akses')
            ->assertDontSee('Nama lengkap');

        $this->post('/pendataanguru/akses', ['access_code' => 'guru2026'])
            ->assertRedirect('/pendataanguru');

        $this->get('/pendataanguru')
            ->assertOk()
            ->assertSee('Formulir Kesediaan MT/MS')
            ->assertSee('Pastikan tidak typo');

        $this->post('/pendataanguru', $this->profilePayload())
            ->assertRedirect(route('public.teacher-availability.success'));

        $teacherProfile = TeacherProfile::query()->firstOrFail();
        $this->assertDatabaseHas('teacher_profiles', [
            'name' => 'Ahmad Fulan',
            'whatsapp_normalized' => '6281234567890',
            'participation_role' => TeacherProfile::ROLE_BOTH,
            'monthly_limit' => 2,
        ]);
        $this->assertNotNull($teacherProfile->signature_path);
        $this->assertNotNull($teacherProfile->document_token_hash);
        Storage::disk('local')->assertExists($teacherProfile->signature_path);
        $this->assertSame(1, TeacherAvailabilityInvite::firstOrFail()->used_count);

        $downloadToken = session('teacher_availability.download_token');
        $this->assertIsString($downloadToken);

        $this->get(route('public.teacher-availability.success'))
            ->assertOk()
            ->assertSee('Surat pernyataan kesediaan sudah dibuat.')
            ->assertSee('Unduh PDF Surat Pernyataan');

        $this->get(route('public.teacher-availability.pdf', [$teacherProfile, 'token-yang-salah']))
            ->assertNotFound();

        $this->get(route('public.teacher-availability.pdf', [$teacherProfile, $downloadToken]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertHeader('content-disposition', 'attachment; filename="surat-kesediaan-guru-ahmad-fulan.pdf"');

        $this->actingAs($this->admin())
            ->get(route('teacher-planning.profiles.statement.preview', $teacherProfile))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertHeader('content-disposition', 'inline; filename="surat-kesediaan-guru-ahmad-fulan.pdf"');
    }

    public function test_duplicate_whatsapp_cannot_create_second_profile(): void
    {
        $invite = TeacherAvailabilityInvite::create([
            'label' => 'Pendataan Guru',
            'token_hash' => hash('sha256', 'GURU2026'),
            'max_uses' => 100,
            'used_count' => 0,
            'expires_at' => now()->addDays(30),
            'is_active' => true,
        ]);
        TeacherProfile::create($this->profileAttributes($invite->id));

        $this->post('/pendataanguru/akses', ['access_code' => 'GURU2026']);
        $this->post('/pendataanguru', $this->profilePayload())
            ->assertSessionHasErrors('whatsapp');

        $this->assertSame(1, TeacherProfile::count());
    }

    public function test_monthly_generator_balances_main_and_backup_within_limits(): void
    {
        $admin = $this->admin();
        $profiles = collect(range(1, 5))->map(fn (int $index) => TeacherProfile::create([
            ...$this->profileAttributes(),
            'name' => "Guru {$index}",
            'public_name' => "Guru {$index}",
            'whatsapp' => "08123456789{$index}",
            'whatsapp_normalized' => "628123456789{$index}",
        ]));
        TeacherScheduleTemplate::create([
            'weekday' => 'monday',
            'rombel' => 'smp',
            'start_time' => '20:00',
            'end_time' => '21:30',
            'is_active' => true,
        ]);
        $period = TeacherSchedulePeriod::create([
            'month' => '2026-08-01',
            'status' => 'draft',
            'created_by' => $admin->id,
        ]);

        $period = app(TeacherSchedulePlanner::class)->generate($period, $admin->id);

        $this->assertCount(5, $period->sessions);
        $this->assertSame(10, $period->sessions->flatMap->assignments->count());
        foreach ($period->sessions as $session) {
            $this->assertCount(2, $session->assignments);
            $this->assertNotSame(
                $session->assignments->firstWhere('role', 'main')->teacher_profile_id,
                $session->assignments->firstWhere('role', 'backup')->teacher_profile_id
            );
        }
        foreach ($profiles as $profile) {
            $this->assertLessThanOrEqual(2, app(TeacherSchedulePlanner::class)->monthlyLoad($profile, $period));
        }
    }

    public function test_generate_without_active_template_returns_to_management_page_with_clear_error(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->from(route('teacher-planning.index', ['month' => '2026-08']))
            ->post(route('teacher-planning.generate'), ['month' => '2026-08'])
            ->assertRedirect(route('teacher-planning.index', ['month' => '2026-08']))
            ->assertSessionHasErrors('templates');

        $this->assertDatabaseCount('teacher_schedule_periods', 0);

        $this->actingAs($admin)
            ->get(route('teacher-planning.index', ['month' => '2026-08']))
            ->assertOk()
            ->assertSee('Jadwal belum bisa dibuat karena belum ada Template Slot Mingguan aktif.')
            ->assertSee('Buat Jadwal Bulanan');
    }

    public function test_confirmation_and_public_calendar_use_private_token_and_public_name(): void
    {
        $admin = $this->admin();
        $scheduleMonth = now()->startOfMonth()->addMonth();
        $profile = TeacherProfile::create([
            ...$this->profileAttributes(),
            'name' => 'Ahmad Fulan Panunggangan',
            'public_name' => 'Ahmad',
        ]);
        $period = TeacherSchedulePeriod::create([
            'month' => $scheduleMonth->toDateString(),
            'status' => 'published',
            'created_by' => $admin->id,
            'published_by' => $admin->id,
            'published_at' => now(),
        ]);
        $session = TeacherScheduleSession::create([
            'period_id' => $period->id,
            'session_date' => $scheduleMonth->copy()->addDays(5)->toDateString(),
            'rombel' => 'smp',
            'start_time' => '20:00',
            'end_time' => '21:30',
            'location' => 'Masjid Sawah Dalam',
            'status' => 'scheduled',
        ]);
        $assignment = app(TeacherSchedulePlanner::class)
            ->createAssignment($session, $profile, 'main', 'manual', true, $admin->id);
        foreach ([
            ['rombel' => 'sma', 'location' => 'Aula Panunggangan'],
            ['rombel' => 'pranikah', 'location' => 'Ruang Pranikah'],
        ] as $sessionData) {
            $additionalSession = TeacherScheduleSession::create([
                'period_id' => $period->id,
                'session_date' => $scheduleMonth->copy()->addDays(5)->toDateString(),
                'rombel' => $sessionData['rombel'],
                'start_time' => '20:00',
                'end_time' => '21:30',
                'location' => $sessionData['location'],
                'status' => 'scheduled',
            ]);
            app(TeacherSchedulePlanner::class)
                ->createAssignment($additionalSession, $profile, 'main', 'manual', true, $admin->id);
        }
        $token = Crypt::decryptString($assignment->confirmation_token_encrypted);

        $this->get(route('public.teacher-confirmation.show', $token))
            ->assertOk()
            ->assertSee('Ahmad Fulan Panunggangan')
            ->assertSee('Pengajar Utama');

        $this->post(route('public.teacher-confirmation.store', $token), [
            'status' => 'confirmed',
            'note' => 'Insyaallah hadir.',
        ])->assertRedirect();

        $this->assertDatabaseHas('teacher_schedule_assignments', [
            'id' => $assignment->id,
            'confirmation_status' => 'confirmed',
            'confirmation_note' => 'Insyaallah hadir.',
        ]);

        $response = $this->getJson(route('public.calendar.events', [
            'start' => $scheduleMonth->toDateString(),
            'end' => $scheduleMonth->copy()->endOfMonth()->toDateString(),
        ]))->assertOk();
        $event = collect($response->json())->firstWhere('type', 'teacher_schedule');

        $this->assertNotNull($event);
        $this->assertSame('KBM', $event['title']);
        $this->assertCount(1, collect($response->json())->where('type', 'teacher_schedule'));
        $this->assertSame(['SMP', 'SMA', 'PRANIKAH'], array_column($event['extendedProps']['sessions'], 'rombel'));
        $this->assertSame(
            ['Masjid Sawah Dalam', 'Aula Panunggangan', 'Ruang Pranikah'],
            array_column($event['extendedProps']['sessions'], 'location')
        );
        $this->assertSame(['Ahmad', 'Ahmad', 'Ahmad'], array_column($event['extendedProps']['sessions'], 'main_teacher'));
        $this->assertStringNotContainsString('Fulan Panunggangan', json_encode($event));
        $this->assertArrayNotHasKey('whatsapp', $event['extendedProps']);
    }

    public function test_admin_can_open_management_page_and_form_link_is_not_in_public_navigation(): void
    {
        $admin = $this->admin();
        $legacyProfile = TeacherProfile::create($this->profileAttributes());

        $this->actingAs($admin)
            ->get(route('teacher-planning.index'))
            ->assertOk()
            ->assertSee('Pendataan &amp; Jadwal Guru', false)
            ->assertSee('Kode Akses Formulir')
            ->assertSee('Data lama ini belum memiliki tanda tangan.')
            ->assertSee('Lihat PDF')
            ->assertSee('data-generate-schedule-trigger', false)
            ->assertSee('data-generate-schedule-confirm', false)
            ->assertSee('data-generate-schedule-submit', false)
            ->assertDontSee('data-confirm="Buat atau hitung ulang draft otomatis', false);

        $this->actingAs($admin)
            ->get(route('teacher-planning.profiles.statement.preview', $legacyProfile))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $navigation = file_get_contents(resource_path('views/layouts/public.blade.php'));
        $this->assertStringNotContainsString('pendataanguru', $navigation);
    }

    public function test_planning_shortcuts_and_admin_account_links_target_existing_controls(): void
    {
        $role = Role::firstOrCreate(['name' => User::ROLE_GURU], ['display_name' => 'Guru', 'description' => 'Guru']);
        $guru = User::factory()->create(['role_id' => $role->id, 'status' => 'active', 'username' => 'guru_ahmad']);
        $linked = TeacherProfile::create(['user_id' => $guru->id] + $this->profileAttributes());
        $unlinked = TeacherProfile::create([
            'name' => 'Zaki', 'whatsapp' => '081234567891', 'whatsapp_normalized' => '6281234567891',
        ] + $this->profileAttributes());

        $this->actingAs($this->admin())->get(route('teacher-planning.index'))
            ->assertOk()
            ->assertSee('href="'.route('teacher-materials.index').'"', false)
            ->assertSeeInOrder([
                'href="#akun-guru"', 'href="#rencana-jadwal-kbm"', 'href="#plotting-guru"',
                'id="rencana-jadwal-kbm"', 'id="plotting-guru"', 'id="data-kesediaan"', 'id="akun-guru"',
                'Akun tertaut:', 'guru_ahmad', 'href="#akun-guru-'.$linked->id.'"', '</summary>',
                'id="akun-guru-'.$linked->id.'"', 'Reset Password Awal', 'Tautkan akun',
                'Akun belum tertaut', 'href="#akun-guru-'.$unlinked->id.'"', '</summary>',
                'id="akun-guru-'.$unlinked->id.'"', 'Buat Akun Guru', 'Tautkan akun',
            ], false);
    }

    public function test_pamong_can_see_account_status_but_not_admin_shortcuts(): void
    {
        $role = Role::firstOrCreate(['name' => User::ROLE_TEACHER], ['display_name' => 'Pamong', 'description' => 'Pamong']);
        $pamong = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        $pamong->pamongPermission()->updateOrCreate([], [
            'menu_permissions' => ['teacher_scheduling'],
            'crud_permissions' => ['teacher_scheduling' => ['view']],
        ]);
        TeacherProfile::create($this->profileAttributes());

        $this->actingAs($pamong)->get(route('teacher-planning.index'))
            ->assertOk()
            ->assertSee('Akun belum tertaut')
            ->assertDontSee('href="#akun-guru-', false)
            ->assertDontSee('Buat Akun Guru')
            ->assertDontSee('Reset Password Awal');
    }

    public function test_admin_can_filter_teacher_names_from_clickable_profile_analytics(): void
    {
        $admin = $this->admin();
        TeacherProfile::create($this->profileAttributes());
        TeacherProfile::create([
            ...$this->profileAttributes(),
            'name' => 'Siti Pakulonan',
            'public_name' => 'Siti',
            'kelompok' => ParticipantProfileOptions::PAKULONAN,
            'whatsapp' => '081234567891',
            'whatsapp_normalized' => '6281234567891',
            'participation_role' => TeacherProfile::ROLE_BACKUP,
            'rombels' => ['sma'],
            'available_nights' => ['friday'],
            'night_priorities' => ['friday' => 1],
            'competencies' => ['practice'],
        ]);

        $overview = $this->actingAs($admin)
            ->get(route('teacher-planning.index'))
            ->assertOk()
            ->assertSee('Analisis Pengisi Formulir')
            ->assertSee('Berdasarkan Kelompok')
            ->assertSee('Kemampuan Materi')
            ->assertSee('Lihat nama');

        $this->assertSame(
            1,
            $overview->viewData('groupStats')->firstWhere('value', ParticipantProfileOptions::PAKULONAN)['count']
        );
        $this->assertSame(
            1,
            $overview->viewData('competencyStats')->firstWhere('value', 'practice')['count']
        );

        $groupResponse = $this->actingAs($admin)->get(route('teacher-planning.index', [
            'profile_filter' => 'group',
            'profile_value' => ParticipantProfileOptions::PAKULONAN,
        ]))->assertOk()->assertSee('Menampilkan 1 nama untuk kategori');

        $this->assertSame(
            ['Siti Pakulonan'],
            $groupResponse->viewData('profiles')->getCollection()->pluck('name')->all()
        );
        $this->assertSame('Pakulonan', $groupResponse->viewData('activeProfileFilter')['label']);

        $nightResponse = $this->actingAs($admin)->get(route('teacher-planning.index', [
            'profile_filter' => 'night',
            'profile_value' => 'monday',
        ]))->assertOk();

        $this->assertSame(
            ['Ahmad Fulan'],
            $nightResponse->viewData('profiles')->getCollection()->pluck('name')->all()
        );
    }

    public function test_admin_can_customize_teacher_form_success_message(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put(route('teacher-planning.success-message.update'), [
                'success_title' => 'Data Anda Berhasil Dikirim',
                'success_message' => "Terima kasih sudah mengisi.\nPengurus akan segera menghubungi Anda.",
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->get(route('public.teacher-availability.success'))
            ->assertOk()
            ->assertSee('Data Anda Berhasil Dikirim')
            ->assertSee('Terima kasih sudah mengisi.')
            ->assertSee('Pengurus akan segera menghubungi Anda.');

        $this->actingAs($admin)
            ->get(route('teacher-planning.index'))
            ->assertOk()
            ->assertSee('Pesan Setelah Formulir Terkirim')
            ->assertSee('Data Anda Berhasil Dikirim');
    }

    public function test_admin_can_delete_unassigned_teacher_profile_and_its_private_signature(): void
    {
        $admin = $this->admin();
        $invite = TeacherAvailabilityInvite::create([
            'label' => 'Pendataan Guru',
            'token_hash' => hash('sha256', 'DELETE01'),
            'max_uses' => 10,
            'used_count' => 1,
            'expires_at' => now()->addDays(30),
            'is_active' => true,
        ]);
        $signaturePath = 'teacher-statements/delete-test/tanda-tangan.png';
        Storage::disk('local')->put($signaturePath, 'signature');
        $teacherProfile = TeacherProfile::create([
            ...$this->profileAttributes($invite->id),
            'signature_path' => $signaturePath,
        ]);

        $this->actingAs($admin)
            ->delete(route('teacher-planning.profiles.destroy', $teacherProfile))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('teacher_profiles', ['id' => $teacherProfile->id]);
        $this->assertSame(0, $invite->fresh()->used_count);
        Storage::disk('local')->assertMissing($signaturePath);
    }

    public function test_admin_cannot_delete_teacher_profile_that_is_still_assigned(): void
    {
        $admin = $this->admin();
        $teacherProfile = TeacherProfile::create($this->profileAttributes());
        $period = TeacherSchedulePeriod::create([
            'month' => now()->startOfMonth()->toDateString(),
            'status' => 'draft',
            'created_by' => $admin->id,
        ]);
        $session = TeacherScheduleSession::create([
            'period_id' => $period->id,
            'session_date' => now()->startOfMonth()->addDays(5)->toDateString(),
            'rombel' => 'smp',
            'start_time' => '20:00',
            'end_time' => '21:30',
            'status' => 'scheduled',
        ]);
        app(TeacherSchedulePlanner::class)
            ->createAssignment($session, $teacherProfile, 'main', 'manual', true, $admin->id);

        $this->actingAs($admin)
            ->from(route('teacher-planning.index'))
            ->delete(route('teacher-planning.profiles.destroy', $teacherProfile))
            ->assertRedirect(route('teacher-planning.index'))
            ->assertSessionHasErrors('teacher_profile');

        $this->assertDatabaseHas('teacher_profiles', ['id' => $teacherProfile->id]);
    }

    public function test_admin_can_delete_monthly_schedule_without_deleting_teacher_or_template(): void
    {
        $admin = $this->admin();
        $teacherProfile = TeacherProfile::create($this->profileAttributes());
        $template = TeacherScheduleTemplate::create([
            'weekday' => 'monday',
            'rombel' => 'smp',
            'start_time' => '20:00',
            'end_time' => '21:30',
            'is_active' => true,
        ]);
        $period = TeacherSchedulePeriod::create([
            'month' => now()->startOfMonth()->toDateString(),
            'status' => 'published',
            'created_by' => $admin->id,
            'published_by' => $admin->id,
            'published_at' => now(),
        ]);
        $session = TeacherScheduleSession::create([
            'period_id' => $period->id,
            'template_id' => $template->id,
            'session_date' => now()->startOfMonth()->addDays(5)->toDateString(),
            'rombel' => 'smp',
            'start_time' => '20:00',
            'end_time' => '21:30',
            'status' => 'scheduled',
        ]);
        $assignment = app(TeacherSchedulePlanner::class)
            ->createAssignment($session, $teacherProfile, 'main', 'manual', true, $admin->id);

        $calendarParameters = [
            'start' => now()->startOfMonth()->toDateString(),
            'end' => now()->endOfMonth()->toDateString(),
        ];
        $this->getJson(route('public.calendar.events', $calendarParameters))
            ->assertOk()
            ->assertJsonFragment(['type' => 'teacher_schedule']);

        $this->actingAs($admin)
            ->get(route('teacher-planning.index', ['month' => now()->format('Y-m')]))
            ->assertOk()
            ->assertSee('data-delete-schedule-trigger', false)
            ->assertSee('data-delete-schedule-confirm', false)
            ->assertSee('data-delete-schedule-submit', false)
            ->assertDontSee('data-confirm="Hapus jadwal', false);

        $this->actingAs($admin)
            ->delete(route('teacher-planning.periods.destroy', $period))
            ->assertRedirect(route('teacher-planning.index', ['month' => now()->format('Y-m')]))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('teacher_schedule_periods', ['id' => $period->id]);
        $this->assertDatabaseMissing('teacher_schedule_sessions', ['id' => $session->id]);
        $this->assertDatabaseMissing('teacher_schedule_assignments', ['id' => $assignment->id]);
        $this->assertDatabaseHas('teacher_profiles', ['id' => $teacherProfile->id]);
        $this->assertDatabaseHas('teacher_schedule_templates', ['id' => $template->id]);

        $eventsAfterDelete = $this->getJson(route('public.calendar.events', $calendarParameters))
            ->assertOk()
            ->json();
        $this->assertNull(collect($eventsAfterDelete)->firstWhere('type', 'teacher_schedule'));
    }

    public function test_admin_can_publish_incomplete_schedule_with_acknowledgement_and_export_it(): void
    {
        $admin = $this->admin();
        $period = TeacherSchedulePeriod::create([
            'month' => '2026-09-01',
            'status' => 'draft',
            'created_by' => $admin->id,
        ]);
        TeacherScheduleSession::create([
            'period_id' => $period->id,
            'session_date' => '2026-09-07',
            'rombel' => 'smp',
            'start_time' => '20:00',
            'end_time' => '21:30',
            'status' => 'scheduled',
        ]);

        $this->actingAs($admin)
            ->patch(route('teacher-planning.periods.publish', $period))
            ->assertSessionHasErrors('warning_acknowledgement');

        $this->actingAs($admin)
            ->patch(route('teacher-planning.periods.publish', $period), [
                'warning_acknowledgement' => 'Tetap diterbitkan sambil mencari pengajar.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('teacher_schedule_periods', [
            'id' => $period->id,
            'status' => 'published',
            'publish_warning_acknowledgement' => 'Tetap diterbitkan sambil mencari pengajar.',
        ]);

        $this->actingAs($admin)
            ->get(route('teacher-planning.export.pdf', $period))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        app(Vite::class)->useHotFile(storage_path('framework/testing-vite-hot'));

        $this->actingAs($admin)
            ->get(route('teacher-planning.export.image', $period))
            ->assertOk()
            ->assertSee('scheduleCanvas', false);
    }

    public function test_whatsapp_reminder_normalizes_legacy_teacher_phone_and_admin_can_set_status(): void
    {
        $admin = $this->admin();
        $teacher = TeacherProfile::create([
            ...$this->profileAttributes(),
            'whatsapp' => '0812-3456-7890',
            'whatsapp_normalized' => '',
        ]);
        $period = TeacherSchedulePeriod::create([
            'month' => now()->startOfMonth()->toDateString(),
            'status' => 'published',
            'created_by' => $admin->id,
            'published_by' => $admin->id,
            'published_at' => now(),
        ]);
        $session = TeacherScheduleSession::create([
            'period_id' => $period->id,
            'session_date' => now()->addDays(3)->toDateString(),
            'rombel' => 'smp',
            'start_time' => '20:00',
            'end_time' => '21:30',
            'status' => 'scheduled',
        ]);
        $assignment = app(TeacherSchedulePlanner::class)
            ->createAssignment($session, $teacher, 'main', 'manual', true, $admin->id);

        $response = $this->actingAs($admin)
            ->post(route('teacher-planning.assignments.whatsapp', [$assignment, 'h3']))
            ->assertRedirect();
        $this->assertStringStartsWith(
            'https://wa.me/6281234567890?text=',
            (string) $response->headers->get('Location')
        );
        $this->assertSame('6281234567890', $teacher->fresh()->whatsapp_normalized);

        $this->actingAs($admin)
            ->patch(route('teacher-planning.assignments.status', $assignment), [
                'confirmation_status' => 'declined',
                'confirmation_note' => 'Dikonfirmasi Admin melalui telepon.',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertDatabaseHas('teacher_schedule_assignments', [
            'id' => $assignment->id,
            'confirmation_status' => 'declined',
            'confirmation_note' => 'Dikonfirmasi Admin melalui telepon.',
        ]);
    }

    private function profilePayload(): array
    {
        return [
            'name' => 'Ahmad Fulan',
            'kelompok' => ParticipantProfileOptions::SAWAH_DALAM_1,
            'whatsapp' => '0812-3456-7890',
            'participation_role' => TeacherProfile::ROLE_BOTH,
            'rombels' => ['smp', 'sma'],
            'available_nights' => ['monday', 'friday'],
            'night_priorities' => ['monday' => '1', 'friday' => '2'],
            'monthly_limit' => '2',
            'competencies' => ['quran', 'class_support'],
            'material_readiness' => 'ready',
            'backup_contact_preference' => 'ready',
            'constraints' => 'Tidak bisa tanggal merah.',
            'signature' => $this->signature(),
            'consent' => '1',
        ];
    }

    private function profileAttributes(?int $inviteId = null): array
    {
        return [
            'invite_id' => $inviteId,
            'name' => 'Ahmad Fulan',
            'public_name' => 'Ahmad',
            'kelompok' => ParticipantProfileOptions::SAWAH_DALAM_1,
            'whatsapp' => '081234567890',
            'whatsapp_normalized' => '6281234567890',
            'participation_role' => TeacherProfile::ROLE_BOTH,
            'rombels' => ['smp'],
            'available_nights' => ['monday'],
            'night_priorities' => ['monday' => 1],
            'monthly_limit' => 2,
            'competencies' => ['quran'],
            'material_readiness' => 'ready',
            'backup_contact_preference' => 'ready',
            'constraints' => null,
            'consent_version' => 'v1',
            'consented_at' => now(),
            'submitted_at' => now(),
            'is_active' => true,
        ];
    }

    private function admin(): User
    {
        $role = Role::firstOrCreate(
            ['name' => User::ROLE_ADMIN],
            ['display_name' => 'Administrator', 'description' => 'Administrator']
        );

        return User::factory()->create([
            'role_id' => $role->id,
            'status' => 'active',
            'password' => Hash::make('password'),
        ]);
    }

    private function signature(): string
    {
        return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
    }
}
