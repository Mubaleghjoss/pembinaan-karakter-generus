<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Siswa;
use App\Models\User;
use App\Services\DeskAttendance;
use App\Services\EventPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EventPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        $role = Role::firstOrCreate(compact('name'), ['display_name'=>$name,'permissions'=>['*'],'is_active'=>true]);
        return User::factory()->create(['role_id'=>$role->id,'status'=>'active','must_change_password'=>false]);
    }

    public function test_kbm_auto_targets_active_assignments_in_matching_grade_only(): void
    {
        $admin = $this->user('admin');
        $mentor = $this->user('teacher');
        $student = Siswa::factory()->create(['school_grade'=>'smp_7']);
        DB::table('pamong_siswa')->insert(['pamong_id'=>$mentor->id,'siswa_id'=>$student->id]);
        $day = '2027-01-04';
        $period = DB::table('teacher_schedule_periods')->insertGetId(['month'=>'2027-01-01','created_by'=>$admin->id]);
        $id = DB::table('teacher_schedule_sessions')->insertGetId(['period_id'=>$period,'rombel'=>'smp',
            'session_date'=>$day,'start_time'=>'18:00','end_time'=>'19:00']);
        $teacher = \App\Models\TeacherProfile::create(['name'=>'Guru','kelompok'=>'A','whatsapp'=>'0800','whatsapp_normalized'=>'0800',
            'participation_role'=>'main','rombels'=>['smp'],'available_nights'=>array_keys(\App\Models\TeacherProfile::NIGHTS),'consented_at'=>now(),'submitted_at'=>now()]);
        DB::table('teacher_schedule_assignments')->insert(['session_id'=>$id,'teacher_profile_id'=>$teacher->id,'role'=>'main',
            'confirmation_token_hash'=>\Illuminate\Support\Str::random(64),'confirmation_token_encrypted'=>'test']);
        $policy = app(EventPolicy::class);
        $this->assertSame([], iterator_to_array($policy->candidates($day,$day)));
        DB::table('teacher_schedule_periods')->where('id',$period)->update(['status'=>'published']);
        $event = $policy->resolve('kbm', (string) $id);
        $this->assertContains($student->id, $event['student_ids']);
        $this->assertSame([$mentor->id], $event['pamong_ids']);
        DB::table('pamong_siswa')->where('pamong_id',$mentor->id)->update(['ended_at'=>now()]);
        $this->assertSame([], $policy->resolve('kbm', (string) $id)['pamong_ids']);
    }

    public function test_calendar_policy_tracks_edits_and_closes_on_cancel(): void
    {
        $this->withoutVite();
        $this->actingAs($this->user('admin'));
        $mentor = $this->user('teacher');
        $other = $this->user('teacher');
        Siswa::factory()->create();
        $day = '2027-01-04';
        $input = ['type'=>'pkg_monthly', 'date'=>$day, 'title'=>'Pertemuan', 'location'=>'Aula',
            'start_time'=>'18:00', 'end_time'=>'19:00', 'grade'=>null, 'audiences'=>['pamong']];
        $this->post(route('desk.calendar.create'), $input)->assertRedirect();
        $policy = app(EventPolicy::class);
        $events = iterator_to_array($policy->candidates($day,$day));
        $this->assertCount(1, $events);
        $s = $events[0];
        $this->assertTrue($s['enabled']);
        $this->assertFalse($s['public']);
        $this->assertSame('17:30', $s['open']->format('H:i'));
        $this->assertSame('18:15', $s['cutoff']->format('H:i'));
        $this->assertSame([], $s['student_ids']);
        $this->assertFalse(app(DeskAttendance::class)->roster($s)->exists());
        $this->assertContains($other->id, $s['pamong_ids']);
        $url = route('desk.calendar.update', $s['id']);
        $changes = ['revision'=>1,'policy_revision'=>1,'enabled'=>0,'public'=>1,'methods'=>['manual','qr'],
            'early'=>20,'late'=>10,'after_end'=>5,'pamong_mode'=>'selected','pamong_ids'=>[$mentor->id],
            'officers'=>[$other->id=>['qr','export']], 'start_time'=>'18:15'] + $input;
        $this->put($url, $changes)->assertRedirect();
        $edited = iterator_to_array($policy->candidates($day,$day))[0];
        $this->assertFalse($edited['enabled']);
        $this->assertTrue($edited['public']);
        $this->assertSame([$mentor->id], $edited['pamong_ids']);
        $this->assertSame(['qr','export'], $edited['officers'][$other->id]);
        $this->assertSame($s['rule']->id, $edited['rule']->id);
        $this->assertNotSame($s['version'], $edited['version']);
        $this->put($url, ['revision'=>2] + $changes)->assertConflict();
        $this->assertSame(2, (int) DB::table('kbm_activities')->value('revision'));
        $this->put($url, ['revision'=>2,'cancel'=>1])->assertRedirect();
        $this->assertSame([], iterator_to_array($policy->candidates($day,$day)));
        $cancelled = $policy->resolve('activity', $s['id']);
        $this->assertFalse($cancelled['public']);
        $this->assertSame([], $cancelled['officers']);
        $this->assertFalse($cancelled['live']);
    }
}
