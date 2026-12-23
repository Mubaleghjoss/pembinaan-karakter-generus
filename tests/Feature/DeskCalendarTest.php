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
