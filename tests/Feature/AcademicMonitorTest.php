<?php

namespace Tests\Feature;

use App\Models\MateriTarget;
use App\Models\Role;
use App\Models\Siswa;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Services\KbmTargets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

final class AcademicMonitorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027, 1, 4)->setTime(21, 5));
    }

    private function user(string $name): User
    {
        $role = Role::firstOrCreate(['name'=>$name], ['display_name'=>$name, 'permissions'=>['*'], 'is_active'=>true]);
        return User::factory()->create(['role_id'=>$role->id, 'status'=>'active']);
    }

    public function test_admin_scope_and_month_validation_also_apply_to_downloads(): void
    {
        $url = route('academic.monitor');
        $this->get($url)->assertRedirect();
        $this->actingAs($this->user('teacher'))->getJson($url.'?format=csv')->assertForbidden();
        $this->actingAs($this->user('admin'))->get($url.'?month=2027-13&format=csv')->assertStatus(422);
        $this->get($url.'?month=2027-01')->assertOk()->assertSee('Belum ada data')->assertSee('Simpan PDF');
    }

    public function test_live_report_uses_independent_journal_delivery_attendance_and_score_evidence(): void
    {
        $admin = $this->user('admin');
        foreach (['smp', 'sma'] as $group) {
            $guru = $this->user('guru');
            $profiles[$group] = TeacherProfile::create(['user_id'=>$guru->id, 'name'=>'Guru '.$group, 'kelompok'=>'test',
                'whatsapp'=>'0800', 'whatsapp_normalized'=>'0800'.$guru->id, 'participation_role'=>'main',
                'rombels'=>[$group], 'available_nights'=>array_keys(TeacherProfile::NIGHTS),
                'consented_at'=>now(), 'submitted_at'=>now()]);
            $users[$group] = $guru;
        }
        foreach (KbmTargets::GRADES as $grade) {
            MateriTarget::create(['target_grade'=>$grade,'category'=>'tajwid','title'=>'Tajwid '.$grade,
                'description'=>'Latihan', 'semester'=>2, 'is_active'=>true, 'created_by'=>$admin->id]);
        }
        $url = route('academic.monitor', ['month'=>'2027-01']);
        $draft = $this->actingAs($admin)->post('/kbm/rencana', ['semester'=>'2','start_time'=>'19:30',
            'holidays'=>'2027-01-01', 'minutes'=>KbmTargets::DEFAULTS])->assertRedirect()->headers->get('Location');
        $this->get($url)->assertDontSee('Tajwid smp_7');
        $this->post($draft, ['confirm'=>'1'])->assertRedirect();
        $lesson = $this->get('/kbm')->viewData('calendar')->firstWhere('rombel', 'smp')['id'];
        Siswa::factory()->create(['school_grade'=>'smp_7','nama'=>'PrivateStudent','status'=>'active','is_active'=>true]);
        $path = '/guru/kbm/sesi/'.$lesson;
        $student = $this->actingAs($users['smp'])->get($path)->viewData('report')['students'][0];
        $this->put($path.'/ruang', ['action'=>'presence','student'=>$student['student'],'status'=>'hadir'])->assertRedirect();
        $this->put($path.'/ruang', ['action'=>'assessment','student'=>$student['student'],'target'=>$student['ratings'][0]['target'],
            'rating'=>'4','verified'=>'1'])->assertRedirect();
        $this->put($path.'/ruang', ['action'=>'delivery','grade'=>'smp_7','pos'=>'other','percent'=>'0'])->assertRedirect();
        $this->put($path.'/jurnal', ['realization_status'=>'sebagian','notes'=>'PrivateJournal'])->assertRedirect();
        DB::table('kbm_duties')->insert(['lesson_id'=>$lesson,'teacher_profile_id'=>$profiles['smp']->id,
            'guru_id'=>$users['smp']->id,'checked_in'=>'2027-01-04 19:20:00']);
        $page = $this->actingAs($admin)->get($url)->assertOk()->assertSee('Sebagian')->assertSee('other: 0%')
            ->assertSee('Tajwid smp_7')->assertDontSee('PrivateStudent')->assertDontSee('PrivateJournal');
        $this->assertSame(1, $page->viewData('counts')['carry']);
        $tables = $page->viewData('tables');
        $this->assertSame(['—'], array_unique(array_column(array_column($tables['teachers'][2], 'cells'), 2)));
        $this->assertEquals(1, collect($tables['attendance'][2])->sum('cells.3'));
        $this->assertEquals(4, collect($tables['progress'][2])->last()['cells'][5]);
        DB::table('kbm_duties')->where('lesson_id', $lesson)->update(['checked_out'=>'2027-01-04 20:30:00']);
        TeacherProfile::whereKey($profiles['smp']->id)->update(['name'=>'=1+1']);
        $this->assertEquals(60, collect($this->get($url)->viewData('tables')['teachers'][2])->firstWhere('cells.2', 60)['cells'][2]);
        $csv = $this->get($url.'&format=csv')->assertOk()->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertStringNotContainsString('PrivateJournal', $csv);
        $this->assertStringNotContainsString('PrivateStudent', $csv);
    }
}
