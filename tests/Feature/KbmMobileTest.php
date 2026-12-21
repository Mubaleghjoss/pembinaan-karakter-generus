<?php

namespace Tests\Feature;

use App\Models\Materi;
use App\Models\MateriFolder;
use App\Models\MateriTarget;
use App\Models\PamongPermission;
use App\Models\Role;
use App\Models\Siswa;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Services\KbmTargets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class KbmMobileTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role): User
    {
        $r = Role::firstOrCreate(['name' => $role], ['display_name' => $role, 'permissions' => ['*'], 'is_active' => true]);
        return User::factory()->create(['role_id' => $r->id, 'status' => 'active', 'password' => Hash::make('Test#12345')]);
    }

    private function teacher(string $rombel): User
    {
        $user = $this->staff('guru');
        TeacherProfile::create([
            'user_id' => $user->id, 'name' => 'Guru '.$rombel, 'kelompok' => 'test', 'whatsapp' => '0800',
            'whatsapp_normalized' => '0800'.$user->id, 'participation_role' => 'main', 'rombels' => [$rombel],
            'available_nights' => array_keys(TeacherProfile::NIGHTS), 'consented_at' => now(), 'submitted_at' => now(),
        ]);
        return $user;
    }

    private function token(string $token): self
    {
        auth()->forgetGuards();
        return $this->withToken($token);
    }

    public function test_guru_forced_rotation_and_legacy_wildcard_are_confined(): void
    {
        $user = $this->teacher('smp');
        $user->update(['must_change_password' => true, 'phone' => '081234567890']);
        $legacy = $user->createToken('old')->plainTextToken;
        $login = ['username' => $user->username, 'password' => 'Test#12345'];
        $issued = $this->postJson('/api/v1/login', $login)->assertOk()->assertJsonPath('user.permissions', [])
            ->assertJsonPath('user.must_change_password', true)->json('token');
        $this->token($legacy)->getJson('/api/v1/kelas-sekolah')->assertForbidden();
        $this->token($issued)->getJson('/api/v1/kbm/sessions')->assertForbidden();
        $this->token($issued)->postJson('/api/v1/refresh')->assertForbidden();
        $this->token($issued)->postJson('/api/v1/change-password', ['current_password' => $login['password'],
            'new_password' => 'Next#98765', 'new_password_confirmation' => 'Next#98765'])->assertOk();
        $this->token($legacy)->getJson('/api/v1/me')->assertUnauthorized();
        $this->token($issued)->getJson('/api/v1/me')->assertUnauthorized();
        $login['username'] = $user->phone;
        $login['password'] = 'Next#98765';
        $fresh = $this->postJson('/api/v1/login', $login)->assertOk()->json('token');
        $this->token($fresh)->getJson('/api/v1/kbm/sessions')->assertOk();
        $this->token($fresh)->getJson('/api/v1/kelas-sekolah')->assertForbidden();
        $this->token($fresh)->postJson('/api/v1/kbm/drafts')->assertForbidden();
        $this->token($user->createToken('old')->plainTextToken)->getJson('/api/v1/notifications')->assertForbidden();
        $fresh = $this->token($fresh)->postJson('/api/v1/refresh')->assertOk()->json('token');
        $this->assertSame(['kbm:guru'], $user->tokens()->latest('id')->first()->abilities);
        $user->teacherProfile()->update(['is_active' => false]);
        $this->token($fresh)->getJson('/api/v1/kbm/sessions')->assertForbidden();
    }

    public function test_semester_coverage_counts_original_grades_not_combined_sessions(): void
    {
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 12, 1));
        $admin = $this->staff('admin');
        $this->teacher('smp');
        $this->teacher('sma');
        MateriTarget::query()->whereIn('target_grade', KbmTargets::GRADES)->update(['is_active' => false]);
        foreach (KbmTargets::GRADES as $grade) {
            foreach (['makna_al_quran', 'makna_al_hadits', 'tajwid'] as $category) {
                MateriTarget::create(['target_grade' => $grade, 'category' => $category, 'title' => 'Simulasi',
                    'description' => 'A;B', 'semester' => 2, 'is_active' => true, 'created_by' => $admin->id]);
            }
        }
        $url = '/api/v1/kbm/drafts';
        $draft = $this->token($admin->createToken('admin')->plainTextToken)->postJson($url, [
            'semester' => 2, 'start_time' => '19:30', 'excluded_dates' => ['2027-01-01'],
        ])->assertOk()->assertJsonPath('data.publishable', true)->json('data');
        $coverage = $draft['coverage'];
        $this->assertTrue($coverage['schedule_ready']);
        $this->assertTrue($coverage['needs_review']);
        $this->assertSame(77, $coverage['meeting_days']);
        $this->assertSame(KbmTargets::GRADES, array_column($coverage['grades'], 'grade'));
        foreach ($coverage['grades'] as $grade) {
            $this->assertCount(3, $grade['positions']);
            foreach ($grade['positions'] as $pos) {
                $this->assertSame([77, 77, 2310, 1, 2], [$pos['meetings'], $pos['assigned_meetings'],
                    $pos['minutes'], $pos['targets'], $pos['parts']]);
                $this->assertSame(['missing_reference'], array_column($pos['issues'], 'code'));
            }
        }
        $this->getJson($url.'/'.$draft['id'])->assertOk()->assertJsonPath('data.coverage', $coverage);
    }

    public function test_publish_catalog_distribution_scope_ownership_and_end_time(): void
    {
        Notification::fake();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027, 1, 4)->setTime(20, 59));
        $admin = $this->staff('admin');
        $a = $admin->createToken('admin')->plainTextToken;
        $g = $this->teacher('smp')->createToken('guru', ['kbm:guru'])->plainTextToken;
        $other = $this->teacher('sma')->createToken('legacy')->plainTextToken;
        $root = MateriFolder::updateOrCreate(['name' => 'PPG', 'parent_id' => null], ['is_active' => true]);
        Materi::create(['judul' => 'PPG test', 'bulan' => '2027-01-01', 'materi_folder_id' => $root->id,
            'is_active' => true, 'rpp_is_enabled' => true, 'rpp_status' => 'published', 'rpp_start_page' => 2,
            'rpp_total_pages' => 104, 'created_by' => $admin->id]);
        $item = $this->token($a)->getJson('/api/v1/kbm/catalog')->assertOk()->json('data.0.id');
        foreach (KbmTargets::GRADES as $grade) {
            MateriTarget::create(['target_grade' => $grade, 'category' => 'tajwid', 'title' => 'Test',
                'description' => "one;two\nthree", 'semester' => 2, 'is_active' => true, 'created_by' => $admin->id]);
        }
        $base = '/api/v1/kbm';
        $input = ['semester' => 2, 'start_time' => '19:30', 'excluded_dates' => ['2027-01-01'], 'materials' => ['smp_7' => [$item]]];
        $draft = $this->postJson("$base/drafts", $input)->assertOk()->assertJsonPath('data.publishable', true)->json('data');
        $url = "$base/drafts/{$draft['id']}/publish";
        $this->assertSame('2027-01-04', $draft['sessions'][0]['date']);
        $this->assertArrayNotHasKey('profile', $draft['sessions'][0]);
        $this->getJson("$base/sessions")->assertJsonCount(0, 'data');
        $this->postJson($url, [])->assertUnprocessable();
        $profile = TeacherProfile::firstOrFail();
        $profile->update(['monthly_limit' => 1]);
        $this->postJson($url, ['confirm' => true])->assertConflict();
        $this->assertDatabaseCount('teacher_schedule_sessions', 0);
        $profile->update(['monthly_limit' => null]);
        $this->postJson($url, ['confirm' => true])->assertOk();
        $this->postJson($url, ['confirm' => true])->assertConflict();
        $this->postJson("$base/drafts", $input)->assertJsonPath('data.publishable', false);
        $student = Siswa::factory()->create(['school_grade' => 'smp_7', 'status' => 'active', 'is_active' => true]);
        $s = $student->createToken('student', ['siswa'])->plainTextToken;
        $rows = collect($this->token($s)->getJson("$base/sessions")->assertOk()->json('data'));
        $this->assertSame(['smp'], $rows->pluck('rombel')->unique()->all());
        $this->assertSame(array_merge(['one','two','three'], array_map(fn ($i) => "Halaman $i", range(2,104))), $rows->pluck('targets')->flatten(1)->pluck('unit')->all());
        $this->assertLessThanOrEqual(1, $rows->max(fn ($r) => count($r['targets'])) - $rows->min(fn ($r) => count($r['targets'])));
        $path = "$base/sessions/".$rows->first()['id'];
        $this->putJson("$path/journal", ['reflection' => 'secret'])->assertConflict();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027, 1, 4)->setTime(21, 0));
        $this->putJson("$path/journal", ['notes' => 'staff'])->assertUnprocessable();
        $this->putJson("$path/journal", ['reflection' => 'first'])->assertOk();
        $this->putJson("$path/journal", ['reflection' => 'secret'])->assertOk();
        $this->getJson($path)->assertJsonPath('data.journal.reflection', 'secret');
        $this->token($other)->getJson($path)->assertNotFound();
        $this->token($student->createToken('parent', ['ortu'])->plainTextToken)->getJson($path)->assertForbidden();
        $pamong = $this->staff('teacher');
        $p = $pamong->createToken('pamong')->plainTextToken;
        PamongPermission::create(['user_id' => $pamong->id, 'menu_permissions' => ['rpp_journals'], 'crud_permissions' => ['rpp_journals' => ['view']]]);
        $this->token($p)->getJson($path)->assertNotFound();
        DB::table('pamong_siswa')->insert(['siswa_id' => $student->id, 'pamong_id' => $pamong->id]);
        foreach ([$p => ['observation' => 'test'], $a => ['evaluation' => 'test'], $g => ['notes' => 'test', 'realization_status' => 'sebagian']] as $token => $entry) {
            $this->token($token)->getJson($path)->assertOk()->assertJsonPath('data.journal', null)->assertDontSee('secret');
            $this->putJson("$path/journal", $entry)->assertOk();
        }
        $this->assertDatabaseCount('kbm_journals', 4);
        $student->update(['school_grade' => 'sma_10', 'target_grade_override' => 'smp_7']);
        $this->token($s)->getJson($path)->assertNotFound();
        Notification::assertNothingSent();
    }

    public function test_existing_guru_can_still_login_to_web_after_mobile_login(): void
    {
        $guru = $this->teacher('smp');
        $this->postJson('/api/v1/login', ['username' => $guru->username, 'password' => 'Test#12345'])->assertOk();
        auth()->forgetGuards();
        $this->post(route('login.post'), ['login' => $guru->username, 'password' => 'Test#12345'])
            ->assertRedirect(route('guru.dashboard'));
        $this->assertAuthenticatedAs($guru, 'web');
        $this->get(route('guru.dashboard'))->assertOk();
        $this->assertSame(1, $guru->tokens()->count());
    }

    private function publishedFixture(): array
    {
        Notification::fake();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027, 1, 5));
        $admin = $this->staff('admin');
        $period = \App\Models\TeacherSchedulePeriod::create(['month' => '2027-01-01', 'status' => 'published',
            'created_by' => $admin->id, 'published_by' => $admin->id, 'published_at' => now(), 'publish_warning_acknowledgement' => 'manual']);
        foreach (KbmTargets::GRADES as $grade) {
            MateriTarget::create(['target_grade' => $grade, 'category' => 'tajwid', 'title' => 'Test',
                'description' => 'one;two', 'semester' => 2, 'is_active' => true, 'created_by' => $admin->id]);
        }
        $planner = app(\App\Services\TeacherSchedulePlanner::class);
        foreach (['smp', 'sma'] as $group) {
            $teacher = $this->teacher($group);
            $teacher->teacherProfile->update(['monthly_limit' => 1]);
            $session = $period->sessions()->create(['session_date' => '2027-01-04', 'rombel' => $group,
                'start_time' => '19:30', 'end_time' => '21:00:00', 'location' => 'A', 'notes' => 'private']);
            $planner->createAssignment($session, $teacher->teacherProfile, 'main')->update(['confirmation_status' => 'confirmed']);
            $rows[$group] = $session;
        }
        $backup = $this->teacher('smp');
        $planner->createAssignment($rows['smp'], $backup->teacherProfile, 'backup');
        $period->sessions()->create(['session_date' => '2027-01-04', 'rombel' => 'pranikah', 'start_time' => '19:30', 'end_time' => '21:00']);
        \App\Models\TeacherSchedulePeriod::create(['month' => '2027-03-01', 'status' => 'draft', 'created_by' => $admin->id]);
        $excluded = [];
        foreach (\Carbon\CarbonPeriod::create('2027-01-01', '2027-06-30') as $day) {
            if (! in_array($day->toDateString(), ['2027-01-04', '2027-02-01'], true)) {
                $excluded[] = $day->toDateString();
            }
        }
        $input = ['semester' => 2, 'start_time' => '19:30', 'excluded_dates' => $excluded];
        $token = $admin->createToken('admin')->plainTextToken;
        $this->token($token);
        return [$input, $rows, $token, $backup];
    }

    public function test_published_sessions_are_visible_then_linked_without_legacy_writes(): void
    {
        [$input, $rows, $token, $backup] = $this->publishedFixture();
        $base = '/api/v1/kbm';
        $before = fn () => [DB::table('teacher_schedule_periods')->whereIn('month', ['2027-01-01', '2027-03-01'])->orderBy('id')->get()->toJson(),
            DB::table('teacher_schedule_sessions')->where('period_id', $rows['smp']->period_id)->orderBy('id')->get()->toJson(),
            DB::table('teacher_schedule_assignments')->whereIn('session_id', [$rows['smp']->id, $rows['sma']->id])->orderBy('id')->get()->toJson()];
        $original = $before();
        $this->getJson("$base/sessions")->assertJsonCount(2, 'data')->assertDontSee('private');
        $id = $this->token($backup->createToken('backup', ['kbm:guru'])->plainTextToken)->getJson("$base/sessions?month=2027-01")
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.can_submit', false)->assertJsonPath('data.0.targets', [])->json('data.0.id');
        $this->getJson("$base/sessions/$id")->assertOk()->assertJsonPath('data.rombel', 'smp');
        $this->putJson("$base/sessions/$id/journal", ['notes' => 'no'])->assertNotFound();
        $student = Siswa::factory()->create(['school_grade' => 'sma_10', 'status' => 'active', 'is_active' => true]);
        $this->token($student->createToken('siswa', ['siswa'])->plainTextToken)->getJson("$base/sessions/$id")->assertNotFound();
        $draft = $this->token($token)->postJson("$base/drafts", $input)->assertOk()->assertJsonPath('data.gaps', [])
            ->assertJsonMissingPath('data.sessions.0.existing')->json('data.id');
        $this->assertDatabaseCount('kbm_lessons', 0);
        $this->assertSame($original, $before());
        $plan = DB::table('kbm_plans')->where('id', $draft);
        $snapshot = json_decode($plan->value('snapshot'), true);
        $snapshot['sessions'][0] = array_reverse($snapshot['sessions'][0], true);
        $plan->update(['snapshot' => json_encode(array_reverse($snapshot, true))]);
        $url = "$base/drafts/$draft/publish";
        $main = $rows['smp']->mainAssignment();
        $main->update(['confirmation_status' => 'declined']);
        $this->postJson($url, ['confirm' => true])->assertConflict();
        $this->assertDatabaseCount('kbm_lessons', 0);
        $main->update(['confirmation_status' => 'confirmed']);
        $this->postJson($url, ['confirm' => true])->assertOk();
        $this->assertSame($original, $before());
        $this->assertDatabaseCount('teacher_schedule_sessions', 5);
        $this->assertDatabaseCount('kbm_lessons', 4);
        $this->assertDatabaseHas('kbm_lessons', ['id' => $id, 'session_id' => $rows['smp']->id]);
        $this->getJson("$base/sessions/$id")->assertJsonPath('data.can_submit', true)->assertJsonCount(3, 'data.targets');
        Notification::assertNothingSent();
    }

    public function test_incomplete_or_unsuitable_month_reports_specific_gaps_without_substitution(): void
    {
        [$input, $rows] = $this->publishedFixture();
        $gaps = fn () => implode(';', app(\App\Services\KbmPlanner::class)->build($input)['gaps']);
        $main = $rows['smp']->mainAssignment();
        $teacher = $main->teacher;
        $teacher->update(['available_nights' => ['tuesday']]);
        $this->assertStringContainsString('2027-01-04 smp: guru utama tidak aktif atau tidak bersedia', $gaps());
        $teacher->update(['available_nights' => ['monday']]);
        $event = \App\Models\ScheduleReminder::create(['title' => 'RPP', 'created_by' => $rows['smp']->period->created_by,
            'start_date' => '2027-01-04', 'start_time' => '19:00', 'end_time' => '19:30', 'target_audience' => 'all',
            'is_active' => true, 'source_type' => 'materi_rpp', 'source_payload' => ['teacher_user_id' => $teacher->user_id]]);
        $this->assertSame('', $gaps());
        $event->update(['end_time' => '19:31']);
        $this->assertStringContainsString('guru utama bentrok', $gaps());
        $event->update(['is_active' => false]);
        $other = $rows['smp']->period->sessions()->where('rombel', 'pranikah')->firstOrFail();
        $extra = app(\App\Services\TeacherSchedulePlanner::class)->createAssignment($other, $teacher, 'backup');
        $this->assertStringContainsString('guru utama bentrok', $gaps());
        $other->update(['start_time' => '21:00', 'end_time' => '22:00']);
        $this->assertStringContainsString('melebihi batas', $gaps());
        $extra->update(['confirmation_status' => 'declined']);
        $this->assertSame('', $gaps());
        $rows['smp']->update(['end_time' => '20:30']);
        $rows['sma']->update(['session_date' => '2027-01-05']);
        $this->assertStringContainsString('2027-01-04 smp: perlu sesi aktif', $gaps());
        $this->assertStringContainsString('2027-01-04 sma: sesi belum ada', $gaps());
        $this->assertDatabaseCount('kbm_lessons', 0);
    }

    public function test_room_is_assignment_only_and_assessments_are_individual(): void
    {
        [$input, $rows, $admin, $guru] = $this->publishedFixture();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027, 1, 4)->setTime(20, 0));
        $base = '/api/v1/kbm';
        $this->postJson("$base/drafts", $input + ['minutes' => ['quran' => 40, 'hadits' => 30, 'other' => 30]])->assertUnprocessable();
        $input['minutes'] = ['quran' => 40, 'hadits' => 20, 'other' => 30];
        $input['overrides'] = [['date' => '2027-01-04', 'minutes' => ['quran' => 20, 'hadits' => 40, 'other' => 30]]];
        $draft = $this->postJson("$base/drafts", $input)->assertOk()->assertJsonPath('data.sessions.0.positions.0.minutes', 20)
            ->assertJsonCount(3, 'data.sessions.0.positions.0.review_grades')->json('data.id');
        $this->postJson("$base/drafts/$draft/publish", ['confirm' => true])->assertOk();
        $id = \App\Services\KbmPlanner::lessonId($rows['smp']->id);
        $path = "$base/sessions/$id";
        $this->getJson("$path/room")->assertForbidden();
        $learner = Siswa::factory()->create(['school_grade' => 'smp_7', 'status' => 'active', 'is_active' => true, 'nama' => 'AAA']);
        Siswa::factory()->create(['school_grade' => 'smp_8', 'status' => 'active', 'is_active' => true, 'nama' => 'BBB']);
        $s = $learner->createToken('student', ['siswa'])->plainTextToken;
        $g = $guru->createToken('teacher', ['kbm:guru'])->plainTextToken;
        $foreign = $this->teacher('sma')->createToken('teacher', ['kbm:guru'])->plainTextToken;
        $this->token($foreign)->getJson("$base/schedule")->assertJsonCount(4, 'data')->assertJsonMissingPath('data.0.targets');
        $this->getJson("$path/room")->assertNotFound();
        $this->putJson("$path/room", [])->assertNotFound();
        $room = $this->token($g)->getJson("$path/room")->assertOk()->assertJsonCount(2, 'data.students')
            ->assertJsonPath('data.metrics.mastery_mean', null)->json('data');
        $a = $room['students'][0];
        $rating = ['action' => 'assessment', 'student' => $a['student'], 'target' => $a['ratings'][0]['target'], 'verified' => true];
        $this->putJson("$path/room", $rating + ['rating' => 6])->assertUnprocessable();
        $this->putJson("$path/room", $rating + ['rating' => 3, 'all' => true])->assertUnprocessable();
        $this->putJson("$path/room", ['student' => $room['students'][1]['student'], 'rating' => 4] + $rating)->assertNotFound();
        foreach ([2, 5] as $value) {
            $this->putJson("$path/room", $rating + ['rating' => $value])->assertOk();
        }
        $this->putJson("$path/room", ['action' => 'delivery', 'grade' => 'smp_7', 'pos' => 'other', 'percent' => 50,
            'notes' => 'internal', 'handover' => 'continue'])->assertOk();
        $presence = ['action' => 'presence', 'student' => $a['student'], 'status' => 'hadir'];
        $this->putJson("$path/room", $presence)->assertOk();
        $this->putJson("$path/room", $presence)->assertConflict();
        $this->assertDatabaseCount('presensi', 1);
        $this->token($s)->getJson("$path/room")->assertForbidden();
        $this->getJson("$path/progress")->assertOk()->assertJsonCount(1, 'data.students')->assertJsonPath('data.students.0.presence', 'hadir')
            ->assertJsonCount(2, 'data.students.0.ratings.0.history')->assertDontSee('internal')->assertDontSee('continue')->assertDontSee('BBB');
        $this->getJson("$base/schedule")->assertJsonCount(4, 'data')->assertJsonMissingPath('data.0.journal');
        $pamong = $this->staff('teacher');
        PamongPermission::create(['user_id' => $pamong->id, 'menu_permissions' => ['rpp_journals'], 'crud_permissions' => ['rpp_journals' => ['view']]]);
        DB::table('pamong_siswa')->insert(['siswa_id' => $learner->id, 'pamong_id' => $pamong->id]);
        $this->token($pamong->createToken('p')->plainTextToken)->getJson("$path/progress")->assertOk()->assertJsonCount(1, 'data.students')->assertDontSee('BBB');
        $this->getJson("$base/reports?period=year&date=2027-01-04")->assertOk()->assertJsonCount(1,'data.students')
            ->assertJsonPath('data.metrics.delivered_grade_minutes',15)->assertDontSee('BBB')->assertDontSee('internal');
        DB::table('pamong_siswa')->update(['ended_at' => now()]);
        $this->getJson("$base/reports?period=year&date=2027-01-04&format=pdf&student=".$a['student'])->assertNotFound();
        $this->getJson("$path/progress")->assertNotFound();
        $this->token($admin)->getJson("$path/progress")->assertOk()->assertJsonPath('data.metrics.mastery_mean', 5)
            ->assertJsonPath('data.metrics.coverage', 0.5)->assertJsonPath('data.metrics.delivered_grade_minutes', 15);
        $next = collect($this->getJson("$base/sessions?month=2027-02")->json('data'))->firstWhere('rombel', 'smp')['id'];
        $this->getJson("$base/sessions/$next/progress")->assertOk()->assertJsonPath('data.previous.0.handover', 'continue')
            ->assertJsonPath('data.metrics.assessed', 0)->assertJsonCount(2, 'data.students.0.ratings.0.history');
        $this->token($s)->getJson("$base/sessions/$next/progress")->assertJsonPath('data.students.0.ratings.0.history.0.lesson', $id)
            ->assertJsonPath('data.students.0.ratings.0.rating', null)->assertDontSee('continue');
        $this->token($g)->putJson("$path/room", $rating + ['rating' => null])->assertOk();
        $this->getJson("$path/room")->assertJsonPath('data.metrics.assessed', 0);
        $rows['smp']->backupAssignment()->update(['confirmation_status' => 'declined']);
        $this->getJson("$path/room")->assertNotFound();
    }

    public function test_real_kmgt_core_portions_and_category_rotation_for_both_terms(): void
    {
        foreach (\App\Support\KmgtSilabusTargets::records() as $record) {
            MateriTarget::create($record);
        }
        foreach ([1, 2] as $semester) {
            $snapshot = app(\App\Services\KbmPlanner::class)->build(['semester' => $semester, 'start_time' => '19:30']);
            $rows = collect($snapshot['sessions'])->where('rombel', 'smp');
            $units = $rows->pluck('targets')->flatten(1)->where('grade', 'smp_7');
            $this->assertFalse($units->contains(fn ($t) => str_starts_with($t['unit'], 'Sumber:')));
            foreach (['quran', 'hadits'] as $pos) {
                $core = $units->where('pos', $pos);
                $this->assertCount($rows->count(), $core);
                $this->assertEqualsWithDelta(1, $core->sum(fn ($t) => ($t['portion'][1] - $t['portion'][0]) / $t['portion'][2]), 0.000001);
            }
            $this->assertGreaterThan(4, $units->where('pos', 'other')->pluck('category')->unique()->count());
        }
    }

    private function singleNightDraft(): array
    {
        $excluded = [];
        foreach (\Carbon\CarbonPeriod::create('2027-01-02', '2027-06-30') as $day) {
            $excluded[] = $day->toDateString();
        }
        return ['semester' => 2, 'start_time' => '19:30', 'capacity' => 100, 'excluded_dates' => $excluded];
    }

    public function test_clear_teacher_survives_recalculation_without_merge_and_pin_restores_assignment(): void
    {
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 12, 20));
        $url = '/api/v1/kbm/drafts';
        $this->token($this->staff('admin')->createToken('admin')->plainTextToken);
        foreach (['smp', 'sma'] as $level) {
            $this->teacher($level)->teacherProfile->update(['rombels' => ['smp', 'sma']]);
        }
        $draft = $this->postJson($url, $this->singleNightDraft())->assertOk()
            ->assertJsonPath('data.supports_clear_teacher', true)->assertJsonPath('data.publishable', true)->json('data');
        $slot = $draft['sessions'][1]['slot'];
        $key = $draft['sessions'][1]['teacher_key'];
        $pin = ['slot' => $slot, 'teacher' => $key];
        $parent = $this->postJson($url, ['from_draft' => $draft['id'], 'pin' => $pin])->assertOk()->json('data.id');
        $original = DB::table('kbm_plans')->where('id', $parent)->first();
        $clear = ['clear_teacher' => ['slot' => $slot]];
        $this->postJson($url, ['from_draft' => $draft['id']] + $clear)->assertOk()
            ->assertJsonPath('data.sessions.1.teacher_cleared', true)->assertJsonPath('data.sessions.1.merge_with', null);
        $id = $this->postJson($url, ['from_draft' => $parent] + $clear)->assertOk()->json('data.id');
        $this->assertNotSame($parent, $id);
        $this->assertEquals($original, DB::table('kbm_plans')->where('id', $parent)->first());
        $copy = $this->postJson($url, ['from_draft' => $id])->assertOk()->json('data.id');
        foreach ([$id, $copy] as $saved) {
            $preview = $this->getJson("$url/$saved")->assertOk()->assertJsonPath('data.supports_clear_teacher', true)
                ->assertJsonPath('data.publishable', false)->assertJsonPath('data.gaps', ['2027-01-01 sma: guru'])->json('data');
            $this->assertArrayNotHasKey($slot, $preview['pins'] ?? []);
            $row = collect($preview['sessions'])->firstWhere('slot', $slot);
            $this->assertTrue($row['teacher_cleared']);
            $this->assertNull($row['teacher']);
            $this->assertNull($row['teacher_key']);
            $this->assertNull($row['merge_with']);
        }
        $this->postJson("$url/$copy/publish", ['confirm' => true])->assertConflict();
        $this->postJson($url, ['from_draft' => $copy] + $clear)->assertUnprocessable();
        foreach ([$key, null] as $teacher) {
            $restored = $this->postJson($url, ['from_draft' => $copy, 'pin' => ['slot' => $slot, 'teacher' => $teacher]])
                ->assertOk()->assertJsonPath('data.publishable', true)->json('data');
            $row = collect($restored['sessions'])->firstWhere('slot', $slot);
            $this->assertFalse($row['teacher_cleared'] ?? false);
            $this->assertSame($key, $row['teacher_key']);
            $this->assertSame($teacher, $restored['pins'][$slot] ?? null);
        }
        $this->assertDatabaseCount('teacher_schedule_sessions', 0);
        $this->assertDatabaseCount('kbm_lessons', 0);
    }

    public function test_clear_teacher_requires_valid_exclusive_patch_and_editable_occupied_owner_slot(): void
    {
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 12, 20));
        $url = '/api/v1/kbm/drafts';
        $owner = $this->staff('admin')->createToken('admin')->plainTextToken;
        $guru = $this->teacher('smp');
        $draft = $this->token($owner)->postJson($url, $this->singleNightDraft())->assertOk()->json('data');
        $slot = collect($draft['sessions'])->firstWhere('rombel', 'smp')['slot'];
        $empty = collect($draft['sessions'])->firstWhere('rombel', 'sma')['slot'];
        $patch = ['from_draft' => $draft['id'], 'clear_teacher' => ['slot' => $slot]];
        $this->token($guru->createToken('guru', ['kbm:guru'])->plainTextToken)->postJson($url, $patch)->assertForbidden();
        $this->token($this->staff('admin')->createToken('admin')->plainTextToken)->postJson($url, $patch)->assertNotFound();
        $this->token($owner)->postJson($url, $this->singleNightDraft() + ['clear_teacher' => ['slot' => $slot]])->assertUnprocessable();
        foreach ([['slot' => $empty], ['slot' => 'bad'], ['slot' => $slot, 'teacher' => null], []] as $invalid) {
            $this->postJson($url, ['clear_teacher' => $invalid] + $patch)->assertUnprocessable();
        }
        $this->postJson($url, $patch + ['pin' => ['slot' => $slot, 'teacher' => null]])->assertUnprocessable();
        $this->postJson($url, $patch + ['room' => ['slot' => $slot, 'name' => null]])->assertUnprocessable();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027, 1, 2));
        $this->postJson($url, $patch)->assertUnprocessable();
        DB::table('kbm_plans')->where('id', $draft['id'])->update(['published_at' => now()]);
        $this->postJson($url, $patch)->assertConflict();
        $this->assertDatabaseCount('kbm_plans', 1);
    }

    public function test_dynamic_partition_pins_locked_move_and_room_scopes(): void
    {
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 12, 20));
        $admin = $this->staff('admin');
        $token = $admin->createToken('admin')->plainTextToken;
        $guru = $this->teacher('smp');
        $second = $this->teacher('smp');
        $this->teacher('sma');
        $both = $this->teacher('sma');
        $both->teacherProfile->update(['rombels' => ['smp','sma']]);
        foreach (KbmTargets::GRADES as $grade) {
            MateriTarget::create(['target_grade' => $grade, 'category' => 'makna_al_quran', 'title' => 'Test '.$grade,
                'semester' => 2, 'is_active' => true, 'created_by' => $admin->id]);
        }
        $excluded = [];
        foreach (\Carbon\CarbonPeriod::create('2027-01-01', '2027-06-30') as $day) {
            if (!in_array($day->toDateString(), ['2027-01-04','2027-01-05'])) {
                $excluded[] = $day->toDateString();
            }
        }
        $base = '/api/v1/kbm';
        $input = ['semester' => 2, 'start_time' => '19:30', 'excluded_dates' => $excluded];
        $this->token($token)->postJson("$base/drafts", $input + ['groups' => ['default' => '7+7,8+9,10+11+12']])->assertUnprocessable();
        $draft = $this->postJson("$base/drafts", $input + ['groups' => ['monday' => '7,8+9,10+11+12',
            '2027-01-04:other' => '7+8+9+10+11+12']])->assertOk()->assertJsonPath('data.gaps', [])->assertJsonCount(9, 'data.sessions')->json('data');
        $first = collect($draft['sessions'])->firstWhere('rombel','k7');
        $piece = $first['targets'][0]['piece'];
        $pin = ['slot' => $first['slot'], 'teacher' => \App\Services\KbmGroups::teacherKey($second->teacherProfile->id)];
        $this->postJson("$base/drafts", ['from_draft' => $draft['id'], 'pin' => ['slot'=>$first['slot'], 'teacher'=>str_repeat('b',64)]])
            ->assertOk()->assertJsonPath('data.publishable', false);
        $this->postJson("$base/drafts", ['from_draft' => $draft['id'], 'move' => ['piece'=>$piece, 'date'=>'2027-01-06']])->assertUnprocessable();
        $edit = $this->postJson("$base/drafts", ['from_draft' => $draft['id'], 'pin' => $pin,
            'move' => ['piece' => $piece, 'date' => '2027-01-05']])->assertOk()->assertJsonPath('data.gaps', [])->json('data');
        $copy = $this->postJson("$base/drafts", ['from_draft' => $edit['id']])->assertOk()->json('data');
        $this->assertSame($edit['sessions'], $copy['sessions']);
        $this->assertSame([], collect($copy['sessions'])->firstWhere('slot',$first['slot'])['targets']);
        $this->assertSame(1, collect($copy['sessions'])->pluck('targets')->flatten(1)->where('piece',$piece)->count());
        $this->postJson("$base/drafts/{$copy['id']}/publish", ['confirm' => true])->assertOk();
        $this->postJson("$base/drafts", ['from_draft' => $copy['id']])->assertConflict();
        $learner = Siswa::factory()->create(['school_grade' => 'smp_7', 'status' => 'active', 'is_active' => true]);
        Siswa::factory()->create(['school_grade' => 'smp_8', 'status' => 'active', 'is_active' => true]);
        $this->travelTo(now('Asia/Jakarta')->setDate(2027,1,4)->setTime(20,45));
        $rows = collect($this->token($learner->createToken('siswa',['siswa'])->plainTextToken)->getJson("$base/sessions")->assertJsonCount(4,'data')->json('data'));
        $this->assertSame(90, $rows->where('date','2027-01-04')->pluck('positions')->flatten(1)->sum('minutes'));
        $this->getJson("$base/reports?period=day&date=2027-01-04")->assertOk()->assertJsonCount(1,'data.grades')
            ->assertJsonPath('data.metrics.planned_grade_minutes',90)->assertJsonCount(3,'data.groups')
            ->assertJsonFragment(['group'=>'k7-8-9-10-11-12']);
        $path = "$base/sessions/".$rows->first()['id'].'/room';
        $this->token($guru->createToken('g',['kbm:guru'])->plainTextToken)->getJson($path)->assertNotFound();
        $student = $this->token($second->createToken('g',['kbm:guru'])->plainTextToken)->getJson($path)->assertOk()
            ->assertJsonCount(1,'data.students')->assertJsonPath('data.metrics.planned_grade_minutes',30)->json('data.students.0.student');
        $this->putJson($path, ['action'=>'delivery','grade'=>'smp_7','pos'=>'other','percent'=>10])->assertNotFound();
        $attendance = ['action'=>'presence','student'=>$student,'status'=>'hadir'];
        $this->putJson($path, $attendance)->assertOk();
        $merged = $rows->firstWhere('rombel','k7-8-9-10-11-12')['id'];
        $this->token($both->createToken('g',['kbm:guru'])->plainTextToken)->putJson("$base/sessions/$merged/room", $attendance)->assertConflict();
        $this->assertDatabaseCount('presensi', 1);
    }

    public function test_verified_context_requires_explicit_authorized_selection_and_deduplicates_sources(): void
    {
        [$input, , , $guru] = $this->publishedFixture();
        $base = '/api/v1/kbm';
        $draft = $this->postJson("$base/drafts", $input)->assertOk()->json('data.id');
        $this->postJson("$base/drafts/$draft/publish", ['confirm'=>true])->assertOk();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027,2,12));
        $child = Siswa::factory()->create(['school_grade'=>'smp_7','status'=>'active','is_active'=>true]);
        $url = "$base/reports?date=2027-01-04&period=semester";
        $key = $this->getJson($url)->assertOk()->assertJsonMissingPath('data.verified_context')
            ->assertJsonMissingPath('data.coaching')->json('data.students.0.student');
        $url .= "&student=$key";
        $other = Siswa::factory()->create(['school_grade'=>'smp_7','status'=>'active','is_active'=>true]);
        foreach ([[$child,'2027-01-01','verified'],[$child,'2027-01-01','verified'],[$child,'2027-01-02','rejected'],
            [$child,'2026-12-31','verified'],[$other,'2027-01-03','verified'],[$child,'2027-05-01','verified']] as [$who,$date,$status]) {
            \App\Models\QuranReadingEntry::create(['siswa_id'=>$who->id,'reading_date'=>$date,'page_start'=>1,'page_end'=>1,
                'surah_start'=>1,'surah_end'=>1,'ayah_start'=>1,'ayah_end'=>7,'status'=>$status,'verified_at'=>now(),
                'submitted_by_type'=>'siswa','submitted_by_id'=>$who->id,'notes'=>'PrivateEvidence']);
        }
        $link = \App\Models\KarakterLuhur::create(['nomor'=>1,'nama'=>'PrivateEvidence','is_active'=>true]);
        $task = \App\Models\Karakter::create(['nama'=>'PrivateEvidence','kategori'=>'harian','karakter_luhur_id'=>$link->id]);
        $submit = fn ($day, $checked) => \App\Models\SiswaKarakterChecklist::create(['siswa_id'=>$child->id,
            'karakter_id'=>$task->id,'checked_at'=>$day,'verified_at'=>$checked,'notes'=>'PrivateEvidence']);
        $submit('2027-01-01', null);
        $winner = $submit('2027-01-01 10:00', now());
        $retry = $submit('2027-01-01 11:00', now());
        $submit('2027-01-02', now())->delete();
        $task->update(['karakter_luhur_id'=>null]);
        $submit('2027-01-03', now());
        foreach ([[$winner,8],[$winner,-3],[$retry,42]] as [$row,$points]) {
            \App\Models\PointTransaction::create(['siswa_id'=>$child->id,'type'=>$points>0?'earned':'spent',
                'source'=>'character','reference_type'=>get_class($row),'reference_id'=>$row->id,'points'=>$points,'description'=>'PrivateEvidence']);
        }
        $expected = ['quran_days'=>1,'task_days'=>2,'linked_characters'=>1,'net_task_points'=>5];
        $this->getJson($url)->assertOk()->assertJsonPath('data.verified_context',$expected)
            ->assertJsonPath('data.coaching.0.source','quran_days')->assertJsonPath('data.coaching.1.source','task_days')
            ->assertJsonPath('data.metrics.mastery_mean',null)->assertDontSee('PrivateEvidence');
        $this->getJson(str_replace('semester','month',$url))->assertJsonMissingPath('data.verified_context');
        $this->token($guru->createToken('guru',['kbm:guru'])->plainTextToken)->getJson($url)->assertOk()
            ->assertJsonMissingPath('data.verified_context')->assertJsonPath('data.coaching', []);
        foreach (['ortu','siswa'] as $role) {
            $this->token($child->createToken('self',[$role])->plainTextToken)->getJson($url)->assertOk()
                ->assertJsonPath('data.verified_context',$expected)->assertDontSee('PrivateEvidence');
            $this->token($other->createToken('other',[$role])->plainTextToken)->getJson($url)->assertNotFound();
        }
    }

    public function test_historical_titles_and_export_tables_match_flutter_display_copy(): void
    {
        foreach (['Muraja’ah hafalan','MUROJA`AH','Muraajaʼah','Muroja-ah','Murojaah Deres hafalan','Deres hafalan hafalan'] as $old) {
            $this->assertSame('A: Deres hafalan!', \App\Services\KbmEvidence::display("A: $old!"));
        }
        foreach ([7,30,90] as $days) {
            foreach (["hafalan_$days", "Hafalan $days hari", "Murojaah Deres hafalan ($days hari)"] as $old) {
                $this->assertSame("Deres hafalan ($days hari)", \App\Services\KbmEvidence::display($old));
            }
        }
        $detail = ['title'=>'Murojaah Deres hafalan','action'=>'murojaah',
            'tasks'=>[['kind'=>'hafalan_30','due'=>'2027-02-01','done'=>false]],
            'rubric'=>['accuracy'=>5,'fluency'=>4,'independence'=>3],
            'rubric_guide'=>['criteria'=>['fluency'=>'Lancar','accuracy'=>'Muraja’ah hafalan']]];
        $tables = \App\Services\KbmReportExport::tables(['metrics'=>[], 'students'=>[], 'details'=>[$detail],
            'grades'=>[], 'duties'=>[], 'groups'=>[]]);
        $this->assertSame(['Deres hafalan','Deres hafalan: 5','Lancar: 4','Kemandirian: 3'], $tables['Rubrik']['body'][0]['cells']);
        $html = view('kbm.print', ['tables'=>$tables,'heading'=>'KBM'])->render();
        $this->assertStringContainsString('Deres hafalan (30 hari)', $html);
        $this->assertDoesNotMatchRegularExpression('/m[uo]r[oa]ja|Deres hafalan Deres|hafalan_/iu', $html);
    }

    public function test_period_reports_export_and_follow_up_are_scoped(): void
    {
        [$input, $rows, $admin, $guru] = $this->publishedFixture();
        $base = '/api/v1/kbm';
        $draft = $this->postJson("$base/drafts", $input)->assertOk()->json('data.id');
        $this->postJson("$base/drafts/$draft/publish", ['confirm'=>true])->assertOk();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027,2,12));
        $child = Siswa::factory()->create(['school_grade'=>'smp_7','status'=>'active','is_active'=>true,'nama'=>'AAA']);
        Siswa::factory()->create(['school_grade'=>'smp_7','status'=>'active','is_active'=>true,'nama'=>'BBB']);
        $url = "$base/reports?date=2027-01-04&period=";
        $report = $this->getJson($url.'year')->assertOk()->assertJsonPath('data.metrics.possible', 2)
            ->assertJsonPath('data.metrics.delivered_grade_minutes', null)->assertJsonPath('data.metrics.mastery_mean', null)
            ->assertJsonPath('data.metrics.overdue', 2)->json('data');
        $own = $report['students'][0]['student'];
        $foreign = $report['students'][1]['student'];
        $this->getJson($url."year&student=$own")->assertOk()->assertJsonCount(1,'data.students')
            ->assertJsonPath('data.students.0.student',$own)->assertJsonCount(1,'data.details')
            ->assertJsonPath('data.metrics.possible',1)->assertDontSee('BBB');
        app(\App\Services\TeacherSchedulePlanner::class)->createAssignment($rows['sma'], $guru->teacherProfile, 'backup');
        $this->getJson($url.'semester')->assertJsonPath('data.to','2027-06-30');
        $this->getJson($url.'week')->assertJsonPath('data.to','2027-01-10');
        $this->token($guru->createToken('guru',['kbm:guru'])->plainTextToken)->getJson($url.'day')->assertOk()
            ->assertJsonCount(1,'data.duties')->assertJsonPath('data.duties.0.hours',1.5);
        $room = "$base/sessions/".\App\Services\KbmPlanner::lessonId($rows['smp']->id).'/room';
        $a = $this->getJson($room)->json('data.students.0');
        $this->putJson($room,['action'=>'assessment','student'=>$a['student'],'target'=>$a['ratings'][0]['target'],'rating'=>2,'verified'=>true])->assertOk();
        $this->token($child->createToken('parent',['ortu'])->plainTextToken)->getJson($url.'month')->assertOk()
            ->assertJsonPath('role','ortu')->assertJsonPath('data.details.0.action','remedial')->assertJsonCount(0,'data.duties')->assertDontSee('BBB');
        foreach (['pdf','xlsx'] as $fmt) {
            $this->getJson($url."month&student=$foreign&format=$fmt")->assertNotFound();
        }
        $this->get($url."month&student=$own&format=pdf")->assertOk()->assertDownload('kbm.pdf');
        $this->assertStringStartsWith('PK', $this->get($url.'month&format=xlsx')->assertOk()->streamedContent());
        $this->token($child->createToken('student',['siswa'])->plainTextToken)->getJson($url.'year')->assertOk()
            ->assertJsonPath('data.metrics.assessed',1)->assertJsonPath('data.metrics.possible',1)->assertDontSee('BBB');
    }

    public function test_swap_is_atomic_and_only_before_teaching(): void
    {
        [$input,$rows] = $this->publishedFixture();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027,1,4)->setTime(19,0));
        $base = '/api/v1/kbm';
        $draft = $this->postJson("$base/drafts",$input)->assertOk()->json('data.id');
        $this->postJson("$base/drafts/$draft/publish",['confirm'=>true])->assertOk();
        foreach (['smp','sma'] as $group) {
            $ids[$group] = \App\Services\KbmPlanner::lessonId($rows[$group]->id);
            $paths[$group] = "$base/sessions/{$ids[$group]}/duty";
            $keys[$group] = $this->getJson($paths[$group])->assertOk()->json('data.main');
        }
        $swap = ['action'=>'swap','main'=>$keys['smp'],'teacher'=>$keys['sma'],'swap_with'=>$ids['sma'],'reason'=>'Darurat'];
        $this->putJson($paths['smp'],$swap)->assertConflict();
        $this->assertDatabaseCount('kbm_replacements',0);
        foreach (['smp','sma'] as $group) {
            $rows[$group]->mainAssignment()->teacher->update(['rombels'=>['smp','sma']]);
        }
        $this->putJson($paths['smp'],$swap)->assertOk();
        $this->getJson($paths['sma'])->assertJsonPath('data.main',$keys['smp']);
        $this->travel(31)->minutes();
        $this->putJson($paths['smp'],['main'=>$keys['sma'],'teacher'=>$keys['smp']]+$swap)->assertConflict();
        $this->assertDatabaseCount('kbm_replacements',2);
    }

    public function test_forgotten_checkout_and_review_survive_assignment_change(): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        $this->withoutVite();
        [$input,$rows,$admin] = $this->publishedFixture();
        $base = '/api/v1/kbm';
        $list = "$base/attendance";
        $draft = $this->postJson("$base/drafts",$input)->assertOk()->json('data.id');
        $this->postJson("$base/drafts/$draft/publish",['confirm'=>true])->assertOk();
        $lesson = \App\Services\KbmPlanner::lessonId($rows['smp']->id);
        $path = "$base/sessions/$lesson/duty";
        $assignment = $rows['smp']->assignments()->where('role','main')->first();
        $user = $assignment->teacher->user;
        $guru = $user->createToken('g',['kbm:guru'])->plainTextToken;
        $this->travelTo(now('Asia/Jakarta')->setDate(2027,1,4)->setTime(19,31));
        $this->token($guru)->putJson($path,['action'=>'in'])->assertOk();
        $this->travel(1)->day();
        $this->putJson($path,['action'=>'out'])->assertConflict();
        $assignment->updateQuietly(['confirmation_status'=>'declined']);
        $this->getJson($path)->assertNotFound();
        $version = $this->getJson($list)->assertOk()->assertJsonPath('data.records.0.lesson',$lesson)->json('data.records.0.version');
        $input = ['action'=>'correct','version'=>$version,'in'=>'2027-01-04 19:31:00','out'=>'2027-01-04 20:00:00','reason'=>'Lupa keluar'];
        $url = "$list/$lesson";
        $this->putJson($url,['reason'=>' ']+$input)->assertUnprocessable();
        $this->putJson($url,['out'=>'2027-01-05 01:00:00']+$input)->assertConflict();
        $this->token($admin)->putJson($url,$input)->assertForbidden();
        $this->token($this->teacher('smp')->createToken('g')->plainTextToken)->getJson($list)->assertJsonCount(0,'data.records');
        $this->putJson($url,$input)->assertNotFound();
        $id = $this->token($guru)->putJson($url,$input)->assertOk()->json('data.id');
        $this->putJson($url,$input)->assertConflict();
        $review = "$list/corrections/$id";
        $yes = ['action'=>'approve','note'=>'Diperiksa'];
        $this->putJson($review,$yes)->assertForbidden();
        $this->assertDatabaseHas('kbm_duties',['lesson_id'=>$lesson,'checked_out'=>null]);
        $this->token($admin)->putJson($review,['action'=>'reject']+$yes)->assertOk();
        $this->putJson($review,$yes)->assertConflict();
        $this->token($guru)->putJson($url,$input)->assertConflict();
        $input['version'] = $this->getJson($list)->json('data.records.0.version');
        $id = $this->putJson($url,$input)->assertOk()->json('data.id');
        $review = "$list/corrections/$id";
        $duties = DB::table('kbm_duties');
        $duties->update(['checked_in'=>'2027-01-04 19:32:00']);
        $this->token($admin)->putJson($review,$yes)->assertConflict();
        $duties->update(['checked_in'=>$input['in']]);
        $other = (string) \Illuminate\Support\Str::uuid();
        $duties->insert(['lesson_id'=>$other,'teacher_profile_id'=>$user->teacherProfile->id,'guru_id'=>$user->id,
            'checked_in'=>'2027-01-04 19:59:00','checked_out'=>'2027-01-04 20:30:00']);
        $this->putJson($review,$yes)->assertConflict();
        DB::table('kbm_duties')->where('lesson_id',$other)->update(['checked_in'=>$input['out']]);
        if (DB::getDriverName() === 'sqlite') {
            // Simulate losing the pending slot between the duty update and decision.
            DB::unprepared("CREATE TRIGGER lose_slot AFTER UPDATE OF checked_out ON kbm_duties
                BEGIN UPDATE kbm_duty_corrections SET pending_duty_id = NULL WHERE pending_duty_id = NEW.id; END");
            try {
                $this->putJson($review,$yes)->assertConflict();
                $this->assertDatabaseHas('kbm_duties',['lesson_id'=>$lesson,'checked_out'=>null]);
                $this->assertDatabaseHas('kbm_duty_corrections',['uuid'=>$id,'status'=>'pending']);
            } finally {
                DB::unprepared('DROP TRIGGER lose_slot');
            }
        }
        $this->putJson($review,$yes)->assertOk()->assertJsonPath('data.status','approved');
        $this->putJson($review,$yes)->assertConflict();
        $this->token($guru)->getJson($list)->assertJsonPath('data.records.1.original_out',null)->assertJsonPath('data.records.1.out',$input['out']);
        $this->actingAs($user, 'web')->get('/guru/kbm/presensi')->assertOk()->assertSee('Lupa keluar')->assertSee('Disetujui');
        $this->actingAs($this->staff('admin'))->get('/kbm/presensi')->assertOk()->assertSee('Diperiksa');
        Notification::assertNothingSent();
    }

    public function test_emergency_and_real_duty_are_scoped(): void
    {
        [$input,$rows,$admin] = $this->publishedFixture();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027,1,4)->setTime(19,0));
        $base = '/api/v1/kbm';
        $draft = $this->postJson("$base/drafts",$input)->assertOk()->json('data.id');
        $this->postJson("$base/drafts/$draft/publish",['confirm'=>true])->assertOk();
        $path = "$base/sessions/".\App\Services\KbmPlanner::lessonId($rows['smp']->id).'/duty';
        $new = $this->teacher('smp');
        $old = $rows['smp']->assignments()->where('role','main')->first()->teacher->user;
        $main = $this->getJson($path)->assertOk()->json('data.main');
        $change = ['action'=>'cover','main'=>$main,'teacher'=>\App\Services\KbmGroups::teacherKey($new->teacherProfile->id),'reason'=>'Sakit'];
        $this->putJson($path,$change)->assertOk();
        $this->putJson($path,$change)->assertConflict();
        $this->token($old->createToken('g',['kbm:guru'])->plainTextToken)->getJson($path)->assertNotFound();
        $guru = $new->createToken('g',['kbm:guru'])->plainTextToken;
        $this->token($guru)->putJson($path,['action'=>'in'])->assertConflict();
        $this->travel(31)->minutes();
        $this->putJson($path,['action'=>'in'])->assertOk();
        $this->putJson($path,['action'=>'in'])->assertConflict();
        $this->travel(20)->minutes();
        $this->putJson($path,['action'=>'out'])->assertOk()->assertJsonPath('data.records.0.seconds',1200);
        $this->getJson("$base/reports?period=day&date=2027-01-04")->assertJsonPath('data.duties.0.actual_seconds',1200);
        $this->travel(2)->days();
        DB::table('kbm_duties')->update(['checked_out'=>'2027-01-05 20:00:00']);
        $this->getJson("$base/reports?period=day&date=2027-01-04")->assertJsonPath('data.duties.0.actual_seconds',5340);
        Notification::assertNothingSent();
    }

    public function test_academic_room_inventory_references_and_publication(): void
    {
        [$input,$rows] = $this->publishedFixture();
        $url = '/api/v1/kbm/drafts';
        $input['rooms'] = [['name'=>'A','capacity'=>20],['name'=>'B','capacity'=>30]];
        $input['capacity'] = 25;
        $this->postJson($url,$input)->assertOk()->assertJsonPath('data.publishable',false);
        $rows['sma']->update(['location'=>'B']);
        $this->postJson($url,['rooms'=>[['name'=>'A','capacity'=>20],['name'=>'a','capacity'=>2]]] + $input)->assertUnprocessable();
        MateriTarget::query()->update(['title'=>'Murojaah hafalan']);
        $plan = $this->postJson($url,$input)->assertOk()->assertJsonPath('data.publishable',true)->json('data');
        $slot = $plan['sessions'][2];
        $target = $slot['targets'][0];
        $this->assertSame('Deres hafalan',$target['title']);
        $this->assertSame('tajwid',$target['rubric_guide']['domain']);
        $this->assertNotSame($slot['room']['name'],$plan['sessions'][3]['room']['name']);
        $patch = ['from_draft'=>$plan['id'],'room'=>['slot'=>$slot['slot'],'name'=>'B'],
            'reference'=>['target'=>$target['key'],'value'=>['type'=>'bab','source'=>'Fixture','context'=>'Buku','from'=>2,'to'=>1]]];
        $this->postJson($url,$patch)->assertUnprocessable()->assertJsonValidationErrors('reference');
        $patch['reference']['value']['to'] = 2;
        $new = $this->postJson($url,$patch)->assertOk()->assertJsonPath('data.sessions.2.room.capacity',25)
            ->assertJsonPath('data.sessions.2.targets.0.reference.status','manual')->json('data.id');
        $this->postJson($url,['from_draft'=>$new,'room'=>['slot'=>$plan['sessions'][3]['slot'],'name'=>'B']])->assertUnprocessable();
        $this->postJson("$url/$new/publish",['confirm'=>true])->assertOk();
        $this->assertDatabaseHas('teacher_schedule_sessions',['rombel'=>$slot['rombel'],'location'=>'B','start_time'=>'19:30:00']);
        $published = collect($this->getJson('/api/v1/kbm/sessions?month=2027-02')->assertOk()->json('data'))->firstWhere('rombel',$slot['rombel']);
        $this->assertSame('B',$published['room']['name']);
        $this->assertSame('manual',$published['targets'][0]['reference']['status']);
    }

    public function test_rubric_tasks_and_private_verified_snapshot(): void
    {
        [$input,$rows,$admin,$guru] = $this->publishedFixture();
        MateriTarget::where('target_grade','smp_7')->update(['category'=>'hafalan']);
        $child = Siswa::factory()->create(['school_grade'=>'smp_7','status'=>'active','is_active'=>true]);
        Siswa::factory()->create(['school_grade'=>'smp_7','status'=>'active','is_active'=>true,'nama'=>'NotVisible']);
        $base = '/api/v1/kbm';
        $this->postJson("$base/drafts",$input+['capacity'=>1])->assertJsonPath('data.publishable',false);
        $draft = $this->postJson("$base/drafts",$input+['capacity'=>2])->assertOk()->json('data.id');
        $this->postJson("$base/drafts/$draft/publish",['confirm'=>true])->assertOk();
        $report = "$base/reports?period=semester&date=2027-01-31";
        $parent = $child->createToken('p',['ortu'])->plainTextToken;
        $student = $this->token($parent)->getJson($report)->assertOk()->json('data.students.0.student');
        $path = "$base/sessions/".\App\Services\KbmPlanner::lessonId($rows['smp']->id).'/room';
        $person = collect($this->token($guru->createToken('g',['kbm:guru'])->plainTextToken)->getJson($path)->assertOk()->json('data.students'))->firstWhere('student',$student);
        $pair = ['student'=>$student,'target'=>$person['ratings'][0]['target']];
        $score = $pair+['action'=>'assessment','verified'=>true,'rubric'=>['accuracy'=>5,'fluency'=>4,'independence'=>3]];
        $this->putJson($path,$score+['rating'=>2])->assertUnprocessable();
        $this->putJson($path,$score+['rating'=>4])->assertOk();
        $rating = collect($this->getJson($path)->json('data.students'))->firstWhere('student',$student)['ratings'][0];
        $this->assertCount(3,$rating['tasks']);
        $pair['assessment'] = $rating['assessment'];
        $this->putJson($path,$pair+['action'=>'remedial'])->assertOk();
        $this->putJson($path,$pair+['action'=>'complete','task'=>$rating['tasks'][0]['id']])->assertOk();
        $request = ['student'=>$student,'date'=>'2027-01-04'];
        $id = $this->token($admin)->postJson("$base/rapor",$request+['action'=>'draft'])->assertOk()->json('data.id');
        $this->token($parent)->getJson($report)->assertJsonPath('data.rapor',null)->assertDontSee('NotVisible');
        $verify = $request+['action'=>'verify','id'=>$id];
        $this->postJson("$base/rapor",$verify)->assertForbidden();
        $this->token($guru->createToken('revision',['kbm:guru'])->plainTextToken)->putJson($path,
            $pair+['action'=>'complete','task'=>$rating['tasks'][1]['id']])->assertOk();
        $this->token($admin)->postJson("$base/rapor",$verify)->assertConflict();
        $replacement = $this->postJson("$base/rapor",$request+['action'=>'draft'])->assertOk()
            ->assertJsonPath('data.status','draft')->json('data.id');
        $this->assertNotSame($id,$replacement);
        $this->postJson("$base/rapor",$verify)->assertConflict();
        $verify['id'] = $replacement;
        $this->postJson("$base/rapor",$verify)->assertOk();
        $this->postJson("$base/rapor",$verify)->assertConflict();
        $this->token($parent)->getJson($report)->assertJsonPath('data.rapor.status','verified')->assertJsonCount(4,'data.rapor.summary.details.0.tasks');
        $sealed = DB::table('kbm_rapor')->value('snapshot');
        $pdf = "$report&format=rapor&version=";
        $this->getJson($pdf.$replacement)->assertOk()->assertHeader('Content-Type','application/pdf');
        $adminUser = \Laravel\Sanctum\PersonalAccessToken::findToken($admin)->tokenable;
        $this->travelTo(now('Asia/Jakarta')->setDate(2027,4,4));
        $admin = $adminUser->createToken('fresh')->plainTextToken;
        $parent = $child->createToken('fresh',['ortu'])->plainTextToken;
        $this->token($parent);
        $queue = "$base/reminders";
        $notice = collect($this->getJson($queue)->assertOk()->assertDontSee('NotVisible')->json('data'))->firstWhere('kind','hafalan_90');
        $this->assertSame('Deres hafalan (90 hari)', $notice['label']);
        $this->assertNull($notice['action']);
        $this->assertFalse($notice['scheduled']);
        $this->getJson($report.'&student='.$student)->assertJsonPath('data.coaching.0.source','task')
            ->assertJsonPath('data.coaching.0.action','Dampingi satu latihan dan bantu anak menunjukkan hasilnya kepada guru.');
        config(['cache.stores.file'=>['driver'=>'array']]);
        $digest = app(\App\Services\KbmReminderDigest::class);
        $digest->tick();
        config(['kbm.scheduled_reminders'=>true]);
        $this->assertSame([], $digest->markers('2027-04-04'));
        $digest->tick();
        $first = $digest->markers('2027-04-04');
        $this->assertArrayHasKey(hash('sha256', $notice['task']), $first);
        $digest->tick();
        $this->assertSame($first, $digest->markers('2027-04-04'));
        $this->getJson($queue.'?window=today')->assertJsonPath('data.0.scheduled',true)->assertJsonPath('data.0.action',null);
        $contact = "$base/sessions/{$notice['lesson']}/contact";
        $fields = $pair+['task'=>$notice['task']];
        $this->putJson($contact,$fields)->assertForbidden();
        $pamong = $this->staff('teacher');
        PamongPermission::create(['user_id'=>$pamong->id,'menu_permissions'=>['rpp_journals'],'crud_permissions'=>['rpp_journals'=>['view']]]);
        $this->token($pamong->createToken('p')->plainTextToken)->putJson($contact,$fields)->assertNotFound();
        DB::table('pamong_siswa')->insert(['pamong_id'=>$pamong->id,'siswa_id'=>$child->id]);
        $this->getJson($queue.'?window=today&state=pending')->assertJsonPath('data.0.action','contact')->assertDontSee('NotVisible');
        $this->putJson($contact,$fields)->assertOk();
        $this->getJson($queue.'?state=pending')->assertDontSee($notice['task']);
        $this->getJson($queue.'?state=contacted')->assertJsonPath('data.0.action',null)->assertJsonPath('data.0.scheduled',false);
        $this->putJson($contact,$fields)->assertConflict();
        $this->token($guru->createToken('g',['kbm:guru'])->plainTextToken)->getJson($queue)->assertOk()->assertJsonFragment(['contacted'=>true,'action'=>'complete']);
        $this->putJson($path,$fields+['action'=>'complete'])->assertOk();
        $this->getJson($queue)->assertDontSee($notice['task']);
        $correct = $request+['id'=>$replacement,'action'=>'correct'];
        $this->token($admin)->postJson("$base/rapor",$correct)->assertUnprocessable();
        $correct['reason'] = 'Koreksi privat';
        $revision = $this->postJson("$base/rapor",$correct)->assertOk()->assertJsonPath('data.version',2)->json('data.id');
        $this->postJson("$base/rapor",$correct)->assertConflict();
        $this->getJson($pdf.$revision.'&student='.$student)->assertNotFound();
        $this->token($parent)->getJson($report)->assertJsonPath('data.rapor.id',$replacement)->assertDontSee('Koreksi privat');
        $verify['id'] = $revision;
        $this->token($admin)->postJson("$base/rapor",$verify)->assertOk()->assertJsonPath('data.history.1.reason','Koreksi privat');
        $this->getJson($pdf.$replacement.'&student='.$student)->assertOk();
        $this->token($parent)->getJson($report)->assertJsonPath('data.rapor.id',$revision)->assertDontSee('Koreksi privat');
        $this->getJson($pdf.$replacement)->assertNotFound();
        $this->getJson($pdf.$revision)->assertOk();
        $this->assertSame($sealed,DB::table('kbm_rapor')->value('snapshot'));
        Notification::assertNothingSent();
    }

    public function test_reminders_keep_other_lessons_and_exclude_replaced_assessments(): void
    {
        [$input,$rows,$admin] = $this->publishedFixture();
        MateriTarget::where('target_grade','smp_7')->update(['category'=>'hafalan','description'=>'one','title'=>'Murojaah']);
        $child = Siswa::factory()->create(['school_grade'=>'smp_7','status'=>'active','is_active'=>true]);
        $base = '/api/v1/kbm';
        $draft = $this->postJson("$base/drafts",$input)->assertOk()->json('data.id');
        $this->postJson("$base/drafts/$draft/publish",['confirm'=>true])->assertOk();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027,2,8));
        $lessons = DB::table('kbm_lessons as l')->join('teacher_schedule_sessions as s','s.id','=','l.session_id')
            ->where('s.rombel','smp')->orderBy('s.session_date')->get(['l.id','l.targets','s.session_date']);
        $this->assertCount(2,$lessons);
        $target = collect(json_decode($lessons[0]->targets,true))->firstWhere('grade','smp_7');
        foreach ([$lessons[0],$lessons[0],$lessons[1]] as $lesson) {
            $this->assertTrue(collect(json_decode($lesson->targets,true))->contains('key',$target['key']));
            app(\App\Services\KbmEvidence::class)->save(['action'=>'assessment','rating'=>4],
                ['lesson_id'=>$lesson->id,'siswa_id'=>$child->id,'guru_id'=>$rows['smp']->mainAssignment()->teacher->user_id,
                    'created_at'=>now(),'updated_at'=>now()], $target,substr($lesson->session_date,0,10));
        }
        $feed = collect($this->token($child->createToken('s',['siswa'])->plainTextToken)->getJson("$base/reminders")
            ->assertOk()->assertDontSee('Murojaah')->json('data'))->whereNotNull('task');
        $this->assertCount(3,$feed);
        $this->getJson("$base/reminders?window=late")->assertJsonCount(2,'data');
        $this->getJson("$base/reminders?window=invalid")->assertUnprocessable();
        $this->travelTo(now('Asia/Jakarta')->subDay());
        $this->token($child->createToken('again',['siswa'])->plainTextToken)->getJson("$base/reminders?window=upcoming")
            ->assertOk()->assertJsonPath('data.0.timing','upcoming')->assertJsonPath('data.0.action',null);
        $this->assertCount(2,$feed->where('lesson',$lessons[0]->id)->where('overdue',true));
        $this->assertCount(1,$feed->where('lesson',$lessons[1]->id)->where('overdue',false));
    }

    public function test_gaps_and_bad_dates_block_publication(): void
    {
        $this->token($this->staff('admin')->createToken('admin')->plainTextToken);
        $input = ['semester' => 1, 'start_time' => '20:00'];
        $this->postJson('/api/v1/kbm/drafts', $input + ['excluded_dates' => ['2027-06-30']])->assertUnprocessable();
        $id = $this->postJson('/api/v1/kbm/drafts', $input)->assertOk()->assertJsonPath('data.publishable', false)
            ->assertJsonPath('data.sessions.0.date', '2027-07-02')->json('data.id');
        $this->postJson("/api/v1/kbm/drafts/$id/publish", ['confirm' => true])->assertConflict();
        $this->assertDatabaseCount('teacher_schedule_sessions', 0);
    }
}
