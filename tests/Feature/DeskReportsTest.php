<?php

namespace Tests\Feature;

use App\Models\Presensi;
use App\Models\Role;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

final class DeskReportsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027, 1, 10)->setTime(18, 0));
    }

    private function login(string $name = 'admin'): User
    {
        $role = Role::firstOrCreate(['name'=>$name], ['display_name'=>$name,'permissions'=>['*'],'is_active'=>true]);
        $user = User::factory()->create(['role_id'=>$role->id,'status'=>'active']);
        $this->actingAs($user);
        return $user;
    }

    public function test_access_filters_and_empty_state(): void
    {
        $url = route('desk.reports');
        $this->getJson($url)->assertUnauthorized();
        $this->login('teacher');
        $this->getJson($url.'?export=xlsx')->assertForbidden();
        $this->login();
        foreach (['month=2027-13','month[]=2027-01','section=notes','export=csv','page=0'] as $query) {
            $this->getJson($url.'?'.$query)->assertUnprocessable();
        }
        $this->get($url)->assertOk()->assertHeader('Cache-Control','no-store, private')
            ->assertViewHas('month','2027-01')->assertSee('Tidak ada data');
    }

    public function test_daily_and_session_totals_do_not_double_count_or_leak_evidence(): void
    {
        $pamong = $this->login('teacher');
        $admin = $this->login();
        $student = Siswa::factory()->create();
        DB::table('pamong_siswa')->insert(['pamong_id'=>$pamong->id, 'siswa_id'=>$student->id]);
        foreach (['2027-01-31','2027-02-01'] as $date) {
            Presensi::create(['siswa_id'=>$student->id,'tanggal'=>$date,'status'=>'hadir','jam_masuk'=>$date.' 18:00:00']);
        }
        foreach (['Pertemuan','Latihan'] as $title) {
            $id = (string) Str::uuid();
            DB::table('kbm_activities')->insert(compact('id','title') + ['type'=>'pkg_monthly','date'=>'2027-01-31',
                'start_time'=>'18:00','end_time'=>'19:00','revision'=>1,'audiences'=>'["siswa"]']);
            $rule = DB::table('desk_attendance_rules')->insertGetId(['source_key'=>'activity:'.$id,'fingerprint'=>str_repeat('x',64),
                'enabled'=>true,'early'=>0,'late'=>0,'after_end'=>0,'methods'=>'["manual"]','revision'=>1,'admin_id'=>$admin->id]);
            DB::table('desk_attendance_entries')->insert(['rule_id'=>$rule,'siswa_id'=>$student->id,'revision'=>1,'admin_id'=>$admin->id,
                'captured_at'=>'2027-01-31 18:00:00','method'=>'manual','status'=>'hadir','evidence'=>'{"proof":"never-export"}']);
        }
        $this->get(route('desk.reports',['section'=>'attendance']))->assertOk()->assertSee('1 kehadiran termasuk')
            ->assertSee('2 catatan termasuk')->assertSee('1 dari 1 Generus')->assertSee('Pertemuan')
            ->assertSee(route('desk.attendance',['source'=>'activity','id'=>$id]))->assertDontSee('never-export');
    }

    public function test_published_session_and_journal_scope(): void
    {
        $guru = $this->login('guru');
        $admin = $this->login();
        $teacher = DB::table('teacher_profiles')->insertGetId(['name'=>'Guru satu','user_id'=>$guru->id,'kelompok'=>'A',
            'whatsapp'=>'08123456789','whatsapp_normalized'=>'628123456789','participation_role'=>'main',
            'consented_at'=>now(),'submitted_at'=>now()]);
        $period = DB::table('teacher_schedule_periods')->insertGetId(['month'=>'2027-01-01','created_by'=>$admin->id,'status'=>'published']);
        $session = DB::table('teacher_schedule_sessions')->insertGetId(['period_id'=>$period,'session_date'=>'2027-01-03',
            'rombel'=>'smp','start_time'=>'18:00','end_time'=>'19:00']);
        DB::table('teacher_schedule_assignments')->insert(['teacher_profile_id'=>$teacher,'session_id'=>$session,'role'=>'main',
            'confirmation_token_hash'=>str_repeat('x',64),'confirmation_token_encrypted'=>'never-export']);
        $plan = (string) Str::uuid();
        $lesson = (string) Str::uuid();
        DB::table('kbm_plans')->insert(['id'=>$plan,'settings'=>'{}','snapshot'=>'{}','created_by'=>$admin->id]);
        DB::table('kbm_lessons')->insert(['id'=>$lesson,'plan_id'=>$plan,'session_id'=>$session,'targets'=>'[]']);
        $this->get(route('desk.reports'))->assertOk()->assertSee('Jurnal terlambat')->assertSee('Guru satu')
            ->assertSee(route('desk.calendar',['month'=>'2027-01','date'=>'2027-01-03']))->assertDontSee('never-export');
        DB::table('kbm_journals')->insert(['lesson_id'=>$lesson,'owner_id'=>$guru->id,'role'=>'guru','owner_type'=>'user','entry'=>'never-export']);
        $this->get(route('desk.reports',['section'=>'guru']))->assertOk()->assertSee('1 jurnal oleh guru tertugas')->assertDontSee('never-export');
        DB::table('teacher_schedule_periods')->where('id',$period)->update(['status'=>'draft']);
        $this->get(route('desk.reports'))->assertOk()->assertSee('0 sesi terbit');
    }

    public function test_real_downloads_and_formula_safe_text(): void
    {
        $this->login();
        $student = Siswa::factory()->create(['nama'=>'=1+1']);
        $pdf = $this->get(route('desk.reports',['export'=>'pdf']))->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $xlsx = $this->get(route('desk.reports',['export'=>'xlsx']))->assertOk()->assertDownload('laporan-operasional-2027-01.xlsx');
        $file = tempnam(sys_get_temp_dir(), 'reports');
        try {
            file_put_contents($file, $xlsx->streamedContent());
            $book = IOFactory::load($file);
            $cell = $book->getSheetByName('Presensi harian Generus')->getCell('A5');
            $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
            $this->assertSame('=1+1', $cell->getValue());
            $this->assertStringNotContainsString($student->qr_secret_salt, json_encode($book->getActiveSheet()->toArray()));
            $book->disconnectWorksheets();
        } finally {
            unlink($file);
        }
    }
}
