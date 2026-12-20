<?php

namespace Tests\Feature;

use App\Models\{AttendanceSchedule, Karakter, KarakterLuhur, Presensi, Siswa, SiswaKarakterChecklist as Work, User};
use App\Services\{MobileDomainEvents, MobileNotificationService as Inbox};
use Illuminate\Support\Facades\DB;

class MobileDomainEventsTest extends MobileNotificationTest
{
    private function start(): void
    {
        config(['fcm.events' => true]);
        $this->travelTo(today()->setTime(10, 0));
    }

    private function staff(string $name = 'admin'): User
    {
        $role = \App\Models\Role::firstOrCreate(['name' => $name], ['display_name' => $name, 'permissions' => ['*'], 'is_active' => true]);
        return User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }

    private function rows(string $category)
    {
        return DB::table(Inbox::INBOX)->where('category', $category);
    }

    private function asAccount($account, string $role = '*'): static
    {
        app('auth')->forgetGuards();
        return $this->withToken($account->createToken('test', [$role])->plainTextToken);
    }

    public function test_api_publication_submission_verification_and_coverage(): void
    {
        $this->start();
        $s = Siswa::factory()->create();
        $admin = $this->staff();
        $this->staff('teacher');
        $link = KarakterLuhur::create(['nomor' => 29, 'nama' => 'Private']);
        foreach (['A', 'B'] as $name) {
            $task = $this->asAccount($admin)->postJson('/api/v1/admin/tugas-pkg/master', [
                'nama' => $name, 'kategori' => 'harian', 'poin' => 5, 'jenis_penyelesaian' => 'checklist', 'karakter_luhur_id' => $link->id,
            ])->assertCreated()->json('data.id');
            $id = $this->asAccount($s, 'siswa')->postJson("/api/v1/tugas-pkg/$task/submit", ['student_note' => 'Private'])->assertCreated()->json('data.id');
            $this->postJson("/api/v1/tugas-pkg/$task/submit")->assertConflict();
            $this->getJson('/api/v1/notifications?category=task')->assertJsonPath('data.0.target', ['type' => 'task', 'id' => $task]);
            $pending = $this->asAccount($admin)->getJson('/api/v1/notifications?category=submission')
                ->assertJsonPath('data.0.target', ['type' => 'submission', 'id' => $id])->json('data.0.id');
            $this->postJson("/api/v1/pamong/verifikasi/$id")->assertOk();
            $this->getJson('/api/v1/notifications/'.$pending)->assertJsonPath('data.target', null);
            $this->asAccount($s, 'siswa')->getJson('/api/v1/notifications?category=verification')
                ->assertJsonPath('data.0.target', ['type' => 'verification', 'id' => $id]);
            $this->getJson('/api/v1/notifications?category=achievement')
                ->assertJsonPath('data.0.target', ['type' => 'achievement', 'id' => $link->id]);
        }
        $this->assertSame(2, $this->rows('task')->count());
        $this->assertSame([$admin->id, $admin->id], $this->rows('submission')->where('account_role', 'staff')->pluck('account_id')->all());
        $this->assertSame(2, $this->rows('submission')->where('account_role', 'ortu')->count());
        $this->assertSame(4, $this->rows('verification')->count());
        $this->assertSame(2, $this->rows('achievement')->count());
        $this->assertStringNotContainsString('Private', DB::table(Inbox::INBOX)->get()->toJson());
        $this->asAccount($admin)->deleteJson("/api/v1/pamong/verifikasi/$id", ['reason' => 'Private'])->assertOk();
        $this->assertSame(6, $this->rows('verification')->count());
    }

    public function test_old_read_notice_uses_current_policy_not_client_hints(): void
    {
        $this->start();
        $student = Siswa::factory()->create();
        $task = Karakter::create(['nama' => 'Test', 'kategori' => 'harian', 'is_active' => true]);
        $notice = $this->rows('task')->where('account_role', 'siswa')->sole();
        $url = '/api/v1/notifications/'.$notice->id;
        $this->asAccount($student, 'siswa')->postJson($url.'/read')->assertOk();
        $this->travel(180)->days();
        config(['fcm.events' => false]);
        $this->asAccount($student, 'siswa')->getJson($url.'?type=announcement&id=99')->assertOk()
            ->assertJsonPath('data.target', ['type' => 'task', 'id' => $task->id]);
        DB::table('mobile_domain_events')->where('event_hash', $notice->event_hash)->update(['expires_at' => now()]);
        $this->getJson($url)->assertJsonPath('data.target', null);
        DB::table('mobile_domain_events')->where('event_hash', $notice->event_hash)->update(['expires_at' => null]);
        $task->update(['is_active' => false]);
        $this->getJson($url)->assertJsonPath('data.target', null);
    }

    public function test_web_task_and_material_activation(): void
    {
        $this->start();
        $admin = $this->staff();
        Siswa::factory()->create();
        $this->actingAs($admin, 'web')->post(route('tugas-pkg.store'), [
            'nama' => 'Baca Buku', 'kategori' => 'harian', 'poin' => 10, 'jenis_penyelesaian' => 'checklist',
        ])->assertRedirect(route('tugas-pkg.master'));
        $this->assertSame(1, $this->rows('task')->count());
        $id = $this->asAccount($admin)->postJson('/api/v1/admin/materi', ['judul' => 'Draft', 'is_active' => false])->assertCreated()->json('data.id');
        $this->assertSame(0, $this->rows('material')->count());
        $this->patchJson('/api/v1/admin/materi/'.$id, ['is_active' => true])->assertOk();
        $this->assertSame(2, $this->rows('material')->count());
    }

    public function test_guru_receives_legacy_events_but_cannot_open_staff_inbox(): void
    {
        $this->checkTeachingTransitions('guru');
    }

    public function test_rpp_period_and_streak_transitions(): void
    {
        $this->checkTeachingTransitions('teacher');
    }

    private function checkTeachingTransitions(string $role): void
    {
        $this->start();
        $admin = $this->staff();
        $teacher = $this->staff($role);
        $student = Siswa::factory()->create();
        $points = \App\Models\SiswaPoint::create(['siswa_id' => $student->id, 'character_streak' => 6, 'last_character_date' => today()->subDay()]);
        $points->update(['character_streak' => 7, 'last_character_date' => today()]);
        $this->assertSame(1, $this->rows('achievement')->count());
        $item = \App\Models\Materi::create(['judul' => 'Test', 'created_by' => $admin->id, 'is_active' => true,
            'rpp_is_enabled' => true, 'rpp_status' => 'draft', 'rpp_start_date' => today(), 'rpp_total_pages' => 3, 'rpp_pages_per_session' => 1]);
        $this->assertSame(0, $this->rows('material')->count());
        DB::transaction(function () use ($admin, $teacher, $item) {
            $item->update(['rpp_status' => 'published']);
            \App\Models\ScheduleReminder::create(['title' => 'Test', 'created_by' => $admin->id, 'start_date' => today()->addDay(), 'start_time' => '12:00',
                'target_audience' => 'all', 'is_active' => true, 'source_type' => 'materi_rpp', 'source_id' => $item->id,
                'journal_assignee_type' => 'user', 'journal_assignee_user_id' => $teacher->id]);
        });
        $this->assertSame(2, $this->rows('material')->count());
        $profile = \App\Models\TeacherProfile::create(['name' => 'Test', 'user_id' => $teacher->id, 'kelompok' => 'Test', 'whatsapp' => '0',
            'whatsapp_normalized' => '0', 'participation_role' => 'main', 'consented_at' => now(), 'submitted_at' => now()]);
        $period = \App\Models\TeacherSchedulePeriod::create(['month' => today()->startOfMonth(), 'created_by' => $admin->id]);
        $session = $period->sessions()->create(['session_date' => today()->addDay(), 'rombel' => 'smp', 'start_time' => '10:00', 'end_time' => '11:00']);
        $session->assignments()->create(['teacher_profile_id' => $profile->id, 'role' => 'main', 'confirmation_token_hash' => 'dummy', 'confirmation_token_encrypted' => 'dummy']);
        $period->update(['status' => 'published', 'published_at' => now()]);
        $this->assertSame([$teacher->id, $teacher->id], $this->rows('material')->where('account_role', 'staff')->pluck('account_id')->all());
        if ($role === 'guru') {
            $this->asAccount($teacher)->getJson('/api/v1/notifications')->assertForbidden();
            $this->getJson('/api/v1/notifications/context/rpp/'.$item->id)->assertForbidden();
            $this->getJson('/api/v1/notifications/context/teaching_period/'.$period->id)->assertForbidden();
            $events = DB::table(Inbox::INBOX.' as i')->join('mobile_domain_events as e', 'i.event_hash', '=', 'e.event_hash')
                ->where('i.account_role', 'staff')->where('i.account_id', $teacher->id)->orderByDesc('i.id')->get();
            $service = app(MobileDomainEvents::class);
            $this->assertSame(['type' => 'teaching_period', 'id' => $period->id], $service->target($events[0], $events[0]));
            $this->assertSame(['type' => 'rpp', 'id' => $item->id], $service->target($events[1], $events[1]));
            $session->assignments()->update(['confirmation_status' => 'declined']);
            $this->assertNull($service->target($events[0], $events[0]));
            return;
        }
        $this->asAccount($teacher)->getJson('/api/v1/notifications')->assertJsonPath('data.0.target', ['type' => 'teaching_period', 'id' => $period->id])
            ->assertJsonPath('data.1.target', ['type' => 'rpp', 'id' => $item->id]);
        $context = '/api/v1/notifications/context/';
        $this->getJson($context.'rpp/'.$item->id)->assertOk()->assertJsonPath('data.type', 'rpp')->assertSee('12:00');
        $teaching = $context.'teaching_period/'.$period->id;
        $this->getJson($teaching)->assertOk()->assertJsonPath('data.id', $period->id)->assertSee('10:00')->assertSee('11:00');
        $session->assignments()->update(['confirmation_status' => 'declined']);
        $this->getJson('/api/v1/notifications')->assertJsonPath('data.0.target', null);
        $this->getJson($teaching)->assertNotFound();
    }

    public function test_scheduled_activation_and_outstanding_only(): void
    {
        $this->start();
        $s = Siswa::factory()->create();
        Siswa::factory()->create();
        Siswa::factory()->create(['status' => 'graduated', 'alumni_can_submit' => false]);
        $data = ['nama' => 'Test', 'kategori' => 'harian', 'is_active' => true];
        DB::beginTransaction();
        Karakter::create($data);
        DB::rollBack();
        $task = Karakter::create($data + ['tanggal_mulai' => today()->addDay(), 'tanggal_selesai' => today()->addDay()]);
        $this->assertDatabaseCount(Inbox::INBOX, 0);
        $this->travelTo(today()->addDay());
        $this->artisan('notifications:events')->assertSuccessful();
        $this->artisan('notifications:events')->assertSuccessful();
        $this->assertSame(2, $this->rows('task')->count());
        Work::create(['siswa_id' => $s->id, 'karakter_id' => $task->id, 'checked_at' => now()]);
        $this->travelTo(today()->setTime(16, 0));
        $this->artisan('notifications:events')->assertSuccessful();
        $this->assertSame(1, $this->rows('reminder')->count());
        $this->assertNotEquals($s->id, $this->rows('reminder')->value('account_id'));
        $task->update(['poin' => 13]);
        $task->update(['is_active' => false]);
        $this->assertSame(6, $this->rows('task')->count());
        $this->assertFalse(app(MobileDomainEvents::class)->mayDeliver($this->rows('reminder')->first()));
    }

    public function test_related_task_and_material_audiences_and_revocation(): void
    {
        $this->start();
        $s = Siswa::factory()->create(['ortu_username' => 'family']);
        $graduate = Siswa::factory()->create(['status' => 'graduated', 'alumni_can_submit' => true, 'ortu_username' => 'former']);
        $teacher = $this->staff('teacher');
        $other = $this->staff('teacher');
        $this->staff('guru');
        $teacher->pamongPermission()->create(['menu_permissions' => ['tracer_karakter', 'materi'], 'crud_permissions' => ['materi' => ['view']]]);
        $other->pamongPermission()->create(['menu_permissions' => ['tracer_karakter', 'materi'], 'crud_permissions' => []]);
        $other->assignedStudents()->create(['siswa_id' => $graduate->id]);
        $assignment = $teacher->assignedStudents()->create(['siswa_id' => $s->id]);
        $group = \App\Models\KelompokBinaan::create(['nama' => 'Test', 'pamong_id' => $teacher->id]);
        $group->anggota()->attach($s);
        $this->asAccount($teacher)->postJson('/api/v1/mobile/device-token', ['token' => 'dummy-device-012345678901234', 'platform' => 'android'])->assertOk();
        $task = Karakter::create(['nama' => 'Test', 'kategori' => 'harian', 'is_active' => true, 'tanggal_selesai' => today()]);
        \App\Models\Materi::create(['judul' => 'Test', 'created_by' => $teacher->id, 'is_active' => true]);
        $guard = app(MobileDomainEvents::class);
        foreach (['task', 'material'] as $category) {
            $this->assertSame([$teacher->id], $this->rows($category)->where('account_role', 'staff')->pluck('account_id')->all());
            $this->assertSame([$s->id], $this->rows($category)->where('account_role', 'ortu')->pluck('account_id')->all());
            foreach ($this->rows($category)->get() as $notice) {
                $this->assertTrue($guard->mayDeliver($notice));
            }
        }
        $this->assertDatabaseCount(Inbox::QUEUE, 2);
        $group->update(['archived_at' => now()]);
        $this->assertTrue($guard->mayDeliver($this->rows('task')->where('account_role', 'staff')->first()));
        $assignment->update(['ended_at' => now()]);
        $teacher->pamongPermission()->update(['crud_permissions' => []]);
        app(\App\Services\MobileDeliveryWorker::class)->run();
        $this->assertSame(2, DB::table(Inbox::QUEUE)->where('status', 'skipped')->count());
        $this->travelTo(today()->setTime(16, 5));
        $guard->tick();
        $parent = $this->rows('reminder')->where('account_role', 'ortu')->sole();
        $this->assertTrue($guard->mayDeliver($parent));
        Work::create(['siswa_id' => $s->id, 'karakter_id' => $task->id, 'checked_at' => now()]);
        $this->assertFalse($guard->mayDeliver($parent));
        $s->update(['ortu_username' => null]);
        $this->assertFalse($guard->mayDeliver($this->rows('material')->where('account_role', 'ortu')->sole()));
    }

    public function test_parent_login_uniqueness_and_missing_domain_policy(): void
    {
        $this->start();
        $student = Siswa::factory()->create(['ortu_username' => 'family']);
        Siswa::factory()->create(['ortu_username' => 'family']);
        Karakter::create(['nama' => 'Test', 'kategori' => 'harian', 'is_active' => true]);
        $this->assertSame(0, $this->rows('task')->where('account_role', 'ortu')->count());
        $student->update(['ortu_username' => 'unique']);
        Karakter::create(['nama' => 'Other', 'kategori' => 'harian', 'is_active' => true]);
        $parent = $this->rows('task')->where('account_role', 'ortu')->where('account_id', $student->id)->sole();
        $this->assertSame('/tasks', $parent->route);
        DB::table('mobile_domain_events')->where('event_hash', $parent->event_hash)->delete();
        $this->assertFalse(app(MobileDomainEvents::class)->mayDeliver($parent));
    }

    public function test_clock_catchup_and_parent_scope(): void
    {
        $this->start();
        $s = Siswa::factory()->create(['ortu_username' => 'family']);
        $schedule = AttendanceSchedule::create(['name' => 'Test', 'is_active' => true, 'target_audience' => 'siswa',
            'open_time' => '10:30', 'late_threshold' => '10:40', 'close_time' => '11:00', 'start_date' => today(), 'end_date' => today()]);
        $guard = app(MobileDomainEvents::class);
        $this->assertTrue($guard->mayDeliver($this->rows('attendance')->where('account_role', 'ortu')->sole()));
        $this->travelTo(today()->setTime(10, 6));
        $guard->tick();
        $this->assertSame(0, $this->rows('reminder')->count());
        $this->travelTo(today()->setTime(10, 34));
        $guard->tick();
        $guard->tick();
        $parent = $this->rows('reminder')->where('account_role', 'ortu')->sole();
        $this->assertTrue($guard->mayDeliver($parent));
        $schedule->update(['open_time' => '10:35']);
        $this->assertFalse($guard->mayDeliver($parent));
        $this->travel(1)->minutes();
        $guard->tick();
        $this->assertSame(2, $this->rows('reminder')->count());
        $this->travelTo(today()->setTime(10, 47));
        $guard->tick();
        $last = $this->rows('reminder')->where('account_role', 'ortu')->latest('id')->first();
        $this->assertTrue($guard->mayDeliver($last));
        Presensi::create(['siswa_id' => $s->id, 'tanggal' => today(), 'jam_masuk' => '10:47', 'status' => 'hadir']);
        $this->assertFalse($guard->mayDeliver($last));
    }

    public function test_pamong_scope_and_summary(): void
    {
        $this->start();
        $student = Siswa::factory()->create();
        $teacher = $this->staff('teacher');
        $other = $this->staff('teacher');
        foreach ([$teacher, $other] as $user) {
            $user->pamongPermission()->create(['menu_permissions' => ['tracer_karakter','presensi'], 'crud_permissions' => ['presensi' => ['view']]]);
        }
        $group = \App\Models\KelompokBinaan::create(['nama' => 'Test', 'pamong_id' => $teacher->id]);
        $group->anggota()->attach($student);
        $teacher->assignedStudents()->create(['siswa_id' => $student->id]);
        $task = Karakter::create(['nama' => 'Test', 'kategori' => 'harian', 'is_active' => true]);
        Work::create(['siswa_id' => $student->id, 'karakter_id' => $task->id, 'checked_at' => now()]);
        $staff = $this->rows('submission')->where('account_role', 'staff');
        $this->assertSame([$teacher->id], $staff->pluck('account_id')->all());
        $group->update(['archived_at' => now()]);
        $this->assertFalse(app(MobileDomainEvents::class)->mayDeliver($staff->first()));
        AttendanceSchedule::create(['name' => 'Test', 'is_active' => true, 'target_audience' => 'siswa',
            'open_time' => '10:00', 'late_threshold' => '10:10', 'close_time' => '11:00', 'days' => [strtolower(today()->format('l'))],
            'start_date' => today(), 'end_date' => today()]);
        $this->travelTo(today()->setTime(11,1));
        $this->artisan('notifications:events')->assertSuccessful();
        $this->assertSame([$teacher->id], $this->rows('attendance')->where('account_role', 'staff')->pluck('account_id')->all());
    }

    public function test_attendance_times_recording_and_audience(): void
    {
        $this->start();
        $s = Siswa::factory()->create();
        $admin = $this->staff();
        $this->actingAs($admin, 'web')->post(route('attendance-schedule.store'), ['name' => 'Test', 'is_active' => true, 'target_audience' => 'siswa',
            'open_time' => '10:00', 'late_threshold' => '10:10', 'close_time' => '11:00', 'days' => [strtolower(today()->addDay()->format('l'))],
            'start_date' => today()->addDay()->toDateString(), 'end_date' => today()->addDay()->toDateString()])->assertRedirect(route('attendance-schedule.index'));
        $schedule = AttendanceSchedule::where('name', 'Test')->firstOrFail();
        $this->assertSame(1, $this->rows('attendance')->count());
        $this->artisan('notifications:events')->assertSuccessful();
        $this->travelTo(today()->addDay()->setTime(9, 30));
        foreach ([[9,30], [10,0], [10,45]] as [$hour,$minute]) {
            $this->travelTo(today()->setTime($hour,$minute));
            $this->artisan('notifications:events')->assertSuccessful();
        }
        $this->assertSame(4, $this->rows('reminder')->where('account_role', 'siswa')->count());
        $this->assertSame(0, $this->rows('reminder')->where('account_role', 'staff')->count());
        $guard = app(MobileDomainEvents::class);
        $last = $this->rows('reminder')->latest('id')->first();
        $this->assertTrue($guard->mayDeliver($last));
        $this->asAccount($admin)->postJson('/api/v1/presensi', ['siswa_id' => $s->id, 'tanggal' => today()->toDateString(), 'jam_masuk' => '10:45', 'status' => 'hadir'])->assertCreated();
        $this->assertFalse($guard->mayDeliver($last));
        $this->assertSame(1, $this->rows('attendance')->where('account_role', 'ortu')->count());
        $schedule->update(['is_active' => false]);
        $this->assertSame(3, $this->rows('attendance')->count());
    }
}
