<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Siswa;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Services\QrTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DeskAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private array $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027, 1, 4)->setTime(18, 10));
        $this->source = ['source'=>'activity', 'id'=>(string) Str::uuid()];
        DB::table('kbm_activities')->insert(['id'=>$this->source['id'], 'type'=>'pkg_monthly', 'title'=>'Pertemuan',
            'date'=>'2027-01-04', 'start_time'=>'18:00', 'end_time'=>'19:00', 'grade'=>'smp_7', 'revision'=>1, 'audiences'=>'["siswa"]']);
    }

    private function login(string $name = 'admin'): User
    {
        $role = Role::firstOrCreate(['name'=>$name], ['display_name'=>$name,'permissions'=>['*'],'is_active'=>true]);
        $user = User::factory()->create(['role_id'=>$role->id,'status'=>'active']);
        $this->actingAs($user);
        return $user;
    }

    private function activate(array $methods = ['manual']): array
    {
        $url = route('desk.attendance', $this->source);
        $version = $this->get($url)->assertOk()->viewData('version');
        $input = $this->source + compact('version','methods') + ['enabled'=>1,'early'=>10,'late'=>5,'after_end'=>10];
        $this->post(route('desk.attendance.save'), $input)->assertRedirect($url);
        $this->postJson(route('desk.attendance.save'), $input)->assertConflict();
        return $this->source + ['version'=>$this->get($url)->assertOk()->viewData('version')];
    }

    public function test_admin_gate_and_audience(): void
    {
        $url = route('desk.attendance');
        $this->getJson($url)->assertUnauthorized();
        $this->login('teacher');
        $this->getJson($url)->assertForbidden();
        $this->login();
        $this->get($url)->assertOk()->assertHeader('Cache-Control','no-store, private');
        DB::table('kbm_activities')->update(['audiences'=>'["ortu"]']);
        $this->getJson(route('desk.attendance', $this->source))->assertNotFound();
    }

    public function test_window_grade_duplicate_and_revision(): void
    {
        $this->login();
        $student = Siswa::factory()->create();
        $other = Siswa::factory()->create(['school_grade'=>'sma_10']);
        $input = $this->activate();
        $url = route('desk.attendance.capture','manual');
        $this->postJson($url, $input + ['siswa_id'=>$other->id])->assertForbidden();
        $input['siswa_id'] = $student->id;
        $this->postJson($url, $input)->assertOk();
        $this->postJson($url, $input)->assertConflict();
        $this->assertDatabaseCount('desk_attendance_entries', 1);
        $this->assertDatabaseHas('presensi',['siswa_id'=>$student->id,'status'=>'terlambat','jam_keluar'=>null]);
        $this->travel(61)->minutes();
        $this->postJson($url, $input)->assertConflict();
        $this->travel(-61)->minutes();
        DB::table('kbm_activities')->update(['revision'=>2,'start_time'=>'18:05']);
        $this->get(route('desk.attendance',$this->source))->assertSee('Jadwal berubah');
        $this->postJson($url, $input)->assertConflict();
        DB::table('kbm_activities')->update(['cancelled_at'=>now()]);
        $this->get(route('desk.attendance',$this->source))->assertSee('Sumber dibatalkan');
    }

    public function test_identity_cannot_be_selected_for_scans(): void
    {
        $this->login();
        $s = Siswa::factory()->create();
        $input = $this->activate(['qr','face']);
        $this->postJson(route('desk.attendance.capture','manual'), $input + ['siswa_id'=>$s->id])->assertForbidden();
        $this->postJson(route('desk.attendance.capture','face'), $input + ['siswa_id'=>$s->id])->assertStatus(422);
        $url = route('desk.attendance.capture','qr');
        $token = app(QrTokenService::class)->generate($s);
        $signature = substr(hash_hmac('sha256', $s->id.$token, $s->qr_secret_salt), 0, 16);
        $qr = "PKG|1|{$s->id}|$token|$signature";
        $this->postJson($url, $input + ['qr'=>$qr.'x'])->assertStatus(422);
        $this->postJson($url, $input + ['qr'=>$qr,'siswa_id'=>$s->id])->assertStatus(422);
        $this->assertDatabaseCount('presensi',0);
        $this->postJson($url, $input + ['qr'=>$qr])->assertOk();
        $this->assertDatabaseHas('presensi',['siswa_id'=>$s->id,'is_verified'=>false]);
    }

    public function test_only_published_kbm_and_no_second_daily_checkin(): void
    {
        $admin = $this->login();
        $input = $this->activate() + ['siswa_id'=>Siswa::factory()->create()->id];
        $url = route('desk.attendance.capture','manual');
        $this->postJson($url, $input)->assertOk();
        $period = DB::table('teacher_schedule_periods')->insertGetId(['month'=>'2027-01-01','created_by'=>$admin->id]);
        $id = DB::table('teacher_schedule_sessions')->insertGetId(['period_id'=>$period,'rombel'=>'smp',
            'session_date'=>'2027-01-04','start_time'=>'18:00','end_time'=>'19:00']);
        $teacher = TeacherProfile::create(['name'=>'Guru','kelompok'=>'A','whatsapp'=>'0800','whatsapp_normalized'=>'0800',
            'participation_role'=>'main','rombels'=>['smp'],'available_nights'=>array_keys(TeacherProfile::NIGHTS),'consented_at'=>now(),'submitted_at'=>now()]);
        DB::table('teacher_schedule_assignments')->insert(['session_id'=>$id,'teacher_profile_id'=>$teacher->id,'role'=>'main',
            'confirmation_token_hash'=>Str::random(64),'confirmation_token_encrypted'=>'test']);
        $this->source = ['source'=>'kbm','id'=>(string) $id];
        $this->getJson(route('desk.attendance',$this->source))->assertNotFound();
        DB::table('teacher_schedule_periods')->where('id',$period)->update(['status'=>'published']);
        $this->postJson($url, $this->activate() + ['siswa_id'=>$input['siswa_id']])->assertOk();
        $this->assertDatabaseCount('desk_attendance_entries',2);
        $this->assertDatabaseCount('presensi',1);
        $this->assertDatabaseHas('presensi',['jam_keluar'=>null]);
    }
}
