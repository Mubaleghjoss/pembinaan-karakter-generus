<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\MobilePeriodController;
use App\Models\Role;
use App\Models\TeacherProfile;
use App\Models\TeacherScheduleAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class DeskCalendarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 11, 1));
    }

    private function staff(string $name = 'admin'): User
    {
        $role = Role::firstOrCreate(['name' => $name], ['display_name' => $name, 'permissions' => ['*'], 'is_active' => true]);
        return User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }

    public function test_session_gate_does_not_grant_mobile_access(): void
    {
        $url = route('desk.calendar');
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($this->staff('teacher'))->getJson($url)->assertForbidden();
        $this->postJson(route('desk.calendar.generate'), ['month'=>'2027-01'])->assertForbidden();
        $admin = $this->staff();
        $admin->forceFill(['must_change_password'=>true])->save();
        $this->actingAs($admin)->getJson($url)->assertForbidden();
        $this->actingAs($this->staff())->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->expectException(HttpException::class);
        app(MobilePeriodController::class)->index(request());
    }

    public function test_legacy_calendar_projects_only_matching_days_and_reuses_private_defaults_without_writes(): void
    {
        $this->actingAs($this->staff());
        $this->get(route('attendance-schedule.index'))->assertRedirect(route('desk.calendar', ['type'=>'legacy']));
        $this->get(route('attendance-schedule.create', ['date'=>'2027-01-04']))
            ->assertRedirect(route('desk.calendar', ['date'=>'2027-01-04']).'#new-activity');
        $window = \App\Models\AttendanceSchedule::create(['name'=>'Jendela uji', 'days'=>['monday'],
            'open_time'=>'08:00', 'close_time'=>'09:30', 'late_threshold'=>'08:25', 'is_active'=>true,
            'target_audience'=>'pamong','description'=>'Catatan privat uji','end_date'=>'2027-01-11']);
        $day = ['date'=>'2027-01-04', 'template'=>$window->id, 'q'=>'Jendela uji'];
        $page = $this->get(route('desk.calendar', $day))->assertOk()->assertSee(route('attendance-schedule.edit', $window))
            ->assertDontSee('Catatan privat uji')->assertSee('name="late" value="25"', false);
        $this->assertSame(['pamong'], $page->viewData('defaults')['audiences']);
        $this->assertSame(['2027-01-04','2027-01-11'], array_keys(array_filter($page->viewData('days'), fn ($events) => $events->isNotEmpty())));
        $this->get(route('desk.calendar', ['date'=>'2027-01-05'] + $day))->assertConflict();
        $this->assertDatabaseCount('kbm_activities', 0);
        $this->assertDatabaseCount('desk_attendance_rules', 0);
    }

    public function test_series_requires_bound_preview_and_rolls_back_on_later_duplicate(): void
    {
        $this->actingAs($this->staff());
        $url = route('desk.calendar.create');
        $base = ['type'=>'pkg_monthly','date'=>'2027-01-01','title'=>'Seri uji','location'=>null,
            'start_time'=>'18:00','end_time'=>'19:00','grade'=>null,'audiences'=>['siswa'],
            'enabled'=>1,'policy_revision'=>0,'early'=>10,'late'=>5,'after_end'=>0,'methods'=>['manual']];
        $monthly = ['repeat'=>'monthly','repeat_until'=>'2027-03-31','monthday'=>31] + $base;
        $this->post($url, ['monthday'=>32] + $monthly)->assertStatus(422);
        $this->post($url, ['weekdays'=>[1]] + $monthly)->assertStatus(422);
        $preview = $this->post($url, $monthly)->assertOk();
        $this->assertSame(['2027-01-31','2027-03-31'], $preview->viewData('dates'));
        $this->assertDatabaseCount('kbm_activities', 0);
        $confirm = ['preview_token'=>$preview->viewData('token')];
        $this->post($url, $confirm)->assertStatus(422);
        $this->post($url, $confirm + ['confirm'=>1,'public'=>1])->assertRedirect();
        $this->assertDatabaseCount('kbm_activity_revisions', 2);
        $this->assertDatabaseCount('desk_attendance_rules', 2);
        $this->assertDatabaseMissing('desk_attendance_rules', ['is_public'=>true]);
        $this->post($url, $confirm + ['confirm'=>1])->assertConflict();
        $weekly = ['repeat'=>'weekly','repeat_until'=>'2027-01-31','weekdays'=>[7]] + $base;
        $this->post($url, ['weekdays'=>[0]] + $weekly)->assertStatus(422);
        $this->post($url, ['repeat_until'=>'2027-12-31','weekdays'=>[1,2]] + $weekly)->assertStatus(422);
        $token = $this->post($url, $weekly)->assertOk()->viewData('token');
        $this->post($url, ['preview_token'=>$token,'confirm'=>1])->assertConflict();
        $this->assertDatabaseCount('kbm_activities', 2);
        $this->assertDatabaseCount('kbm_activity_revisions', 2);
        $this->assertDatabaseCount('desk_attendance_rules', 2);
        $preview = $this->post($url, ['type'=>'extra_activity','public'=>1] + $weekly)->assertOk();
        $this->post($url, ['preview_token'=>$preview->viewData('token'),'confirm'=>1])->assertRedirect();
        $this->assertSame(5, DB::table('desk_attendance_rules')->where('is_public', true)->count());
    }

    public function test_activity_revision_filter_and_cancel(): void
    {
        $admin = $this->staff();
        $this->actingAs($admin);
        $input = ['type'=>'pkg_monthly', 'date'=>'2027-01-04', 'title'=>'Pertemuan bulanan', 'location'=>'Aula',
            'start_time'=>'18:00', 'end_time'=>'19:00', 'grade'=>null, 'audiences'=>['siswa']];
        $this->post(route('desk.calendar.create'), $input)->assertRedirect();
        $id = DB::table('kbm_activities')->value('id');
        $day = ['month'=>'2027-01', 'date'=>$input['date']];
        $this->get(route('desk.calendar', $day))->assertOk()->assertSee($input['title'])
            ->assertSee(route('desk.attendance', ['source'=>'activity', 'id'=>$id]))->assertSee('name="_token"', false);
        $this->get(route('desk.calendar', $day + ['type'=>'kbm']))->assertOk()->assertDontSee($input['title']);
        $url = route('desk.calendar.update', $id);
        $this->put($url, ['revision'=>1, 'type'=>'extra_activity'] + $input)->assertRedirect();
        $this->put($url, ['revision'=>1, 'cancel'=>1])->assertConflict();
        $this->put($url, ['revision'=>2, 'cancel'=>1])->assertRedirect();
        $this->assertDatabaseHas('kbm_activity_revisions', ['activity_id'=>$id, 'revision'=>3, 'actor_id'=>$admin->id]);
        $this->get(route('desk.calendar', $day))->assertOk()->assertSee('Dibatalkan');
    }

    public function test_monthly_plans_remain_private_and_published_sessions_link_numeric_attendance_and_uuid_journals(): void
    {
        $admin = $this->staff();
        $this->actingAs($admin);
        foreach (['smp','sma'] as $i=>$level) {
            TeacherProfile::create(['name'=>'Guru '.$level, 'kelompok'=>'test', 'whatsapp'=>'0800'.$i,
                'whatsapp_normalized'=>'0800'.$i, 'participation_role'=>'main', 'rombels'=>[$level],
                'available_nights'=>array_keys(TeacherProfile::NIGHTS), 'consented_at'=>now(), 'submitted_at'=>now()]);
        }
        $month = '2027-01';
        $this->post(route('desk.calendar.generate'), compact('month') + ['advanced'=>1, 'weekdays'=>['monday','tuesday'],
            'excluded_dates'=>['2027-01-11'], 'rooms'=>[['name'=>'A','capacity'=>50],['name'=>'B','capacity'=>50]]])->assertRedirect();
        $id = DB::table('kbm_plans')->value('id');
        $preview = route('desk.calendar', ['month'=>$month,'plan'=>$id]);
        $this->get($preview)->assertOk()->assertSee('Libur draf')->assertSee('Pin guru')->assertSee('Pin ruang');
        $this->actingAs($this->staff())->get($preview)->assertNotFound();
        $this->actingAs($admin)->post(route('desk.calendar.publish', $id), compact('month'))->assertStatus(422);
        $this->post(route('desk.calendar.publish', $id), compact('month') + ['confirm'=>1])->assertRedirect();
        $main = TeacherScheduleAssignment::whereHas('session', fn ($q) => $q->whereDate('session_date', '2027-01-04')->where('rombel','smp'))->firstOrFail();
        $lesson = DB::table('kbm_lessons')->where('session_id', $main->session_id)->value('id');
        $response = $this->get(route('desk.calendar', ['month'=>$month, 'date'=>'2027-01-04']))->assertOk()
            ->assertSee(route('desk.attendance', ['source'=>'kbm','id'=>$main->session_id]))->assertSee(route('staff.kbm.show', $lesson));
        $revision = $response->viewData('revisions')->get($lesson);
        $payload = ['lesson'=>$lesson, 'version'=>$revision['version'], 'date'=>'2027-01-05', 'start_time'=>'21:00', 'reason'=>'Penyesuaian waktu'];
        $this->post(route('desk.calendar.revise'), $payload)->assertRedirect();
        $this->post(route('desk.calendar.revise'), $payload)->assertConflict();
        $this->get(route('desk.calendar', ['date'=>'2027-01-05']))->assertOk()->assertSee('Penyesuaian waktu');
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
