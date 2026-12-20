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
