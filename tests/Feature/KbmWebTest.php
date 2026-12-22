<?php

namespace Tests\Feature;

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

class KbmWebTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027, 1, 4)->setTime(21, 5));
    }

    private function staff(string $role, ?string $group = null): User
    {
        $r = Role::firstOrCreate(['name' => $role], ['display_name' => $role, 'permissions' => ['*'], 'is_active' => true]);
        $user = User::factory()->create(['role_id' => $r->id, 'status' => 'active', 'password' => Hash::make('Test#12345')]);
        if ($group) {
            TeacherProfile::create(['user_id' => $user->id, 'name' => 'Guru '.$group, 'kelompok' => 'test',
                'whatsapp' => '0800', 'whatsapp_normalized' => '0800'.$user->id, 'participation_role' => 'main',
                'rombels' => [$group], 'available_nights' => array_keys(TeacherProfile::NIGHTS),
                'consented_at' => now(), 'submitted_at' => now()]);
        }
        return $user;
    }

    public function test_browser_dynamic_preview_and_regeneration_keep_rules(): void
    {
        $this->travelTo(now('Asia/Jakarta')->setDate(2026,12,1));
        $this->actingAs($this->staff('admin'));
        $input = ['semester'=>'2','start_time'=>'19:30','minutes'=>KbmTargets::DEFAULTS,'room_lines'=>"Aula Barat 20\nTimur 30",
            'group_lines'=>"default 7+8+9,10+11+12\n2027-01-04:other 7+8+9+10+11+12"];
        $url = $this->post('/kbm/rencana', $input)->assertRedirect()->headers->get('Location');
        $this->get($url)->assertOk()->assertSee('K7-8-9-10-11-12')->assertSee('Aula Barat')->assertSee('Penempatan ruang')->assertSee('Ganti atau kunci guru')
            ->assertSee('Cakupan kurikulum')->assertSee('Jadwal belum siap')->assertSee('Rujukan manual belum diverifikasi')
            ->assertSee('kendala jadwal')->assertSee('Guru belum ditugaskan')->assertSee('Tambah guru')
            ->assertSee('Pilih bulan, lalu buka satu sesi')->assertSee('Januari 2027')
            ->assertDontSee('2027-01-01 k7-8-9: guru')->assertDontSee('Terbitkan jadwal');
        $next = $this->post('/kbm/rencana', ['from_draft'=>basename($url)])->assertRedirect()->headers->get('Location');
        $this->assertNotSame($url, $next);
        $this->get($next)->assertOk()->assertSee('K7-8-9-10-11-12');
        $this->actingAs($this->staff('guru','smp'))->post('/kbm/rencana', ['from_draft'=>basename($url)])->assertForbidden();
    }

    public function test_parent_report_is_read_only_and_rejects_ambiguous_guards(): void
    {
        $child = Siswa::factory()->create(['school_grade'=>'smp_7','status'=>'active','is_active'=>true]);
        $this->actingAs($child,'ortu')->get('/ortu/kbm/rekap')->assertOk()->assertSee('Unduh Excel')->assertDontSee('Jadwal saya');
        $this->actingAs($child,'siswa')->get('/ortu/kbm/rekap?format=pdf')->assertForbidden();
    }

    public function test_portal_guards_and_forced_password(): void
    {
        $this->get('/kbm')->assertRedirect();
        $this->get('/siswa/kbm/jadwal')->assertRedirect(route('siswa.login'));
        $this->flushSession();
        $guru = $this->staff('guru', 'smp');
        $guru->update(['must_change_password' => true]);
        $this->post('/login', ['login' => $guru->email, 'password' => 'Test#12345'])->assertRedirect(route('guru.password.initial'));
        $this->get('/guru/kbm')->assertRedirect(route('guru.password.initial'));
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->actingAs($this->staff('teacher'))->get('/kbm')->assertForbidden();
        $this->actingAs($this->staff('admin'))->get('/guru/kbm')->assertForbidden();
        $this->getJson('/api/v1/kbm/sessions')->assertForbidden();
    }

    public function test_browser_publication_room_journal_and_progress_scopes(): void
    {
        $admin = $this->staff('admin');
        $guru = $this->staff('guru', 'smp');
        $other = $this->staff('guru', 'sma');
        foreach (KbmTargets::GRADES as $grade) {
            MateriTarget::create(['target_grade' => $grade, 'category' => 'tajwid', 'title' => 'Tajwid '.$grade,
                'description' => 'Latihan', 'semester' => 2, 'is_active' => true, 'created_by' => $admin->id]);
        }
        $this->actingAs($admin)->get('/kbm/rencana')->assertOk()->assertSee('Susun draf');
        $input = ['semester' => '2', 'start_time' => '19:30', 'holidays' => '2027-01-01', 'changes' => '2027-01-04 40 25 25',
            'minutes' => ['quran' => '30', 'hadits' => '30', 'other' => '30']];
        $this->post('/kbm/rencana', ['changes' => '2027-01-04 40 25 30'] + $input)->assertStatus(422)->assertSessionMissing('_old_input');
        $url = $this->post('/kbm/rencana', $input)->assertRedirect()->headers->get('Location');
        $this->get($url)->assertOk()->assertSee('40 menit')->assertSee('Terbitkan jadwal');
        $this->post($url)->assertStatus(422);
        $this->post($url, ['confirm' => '1'])->assertRedirect($url);
        $this->post($url, ['confirm' => '1'])->assertConflict();
        $lesson = $this->get('/kbm')->assertOk()->viewData('calendar')->firstWhere('rombel', 'smp');
        $path = '/kbm/sesi/'.$lesson['id'];
        $session = DB::table('kbm_lessons')->where('id', $lesson['id'])->value('session_id');
        $this->put(route('teacher-planning.sessions.assign', [$session, 'main']), [])->assertConflict();
        $this->actingAs($other)->get('/guru/kbm?kalender=terbit')->assertOk()->assertSee('SMP')->assertDontSee('Buka sesi');
        $this->get('/guru'.$path)->assertNotFound();
        $this->put('/guru'.$path.'/ruang', ['action' => 'delivery'])->assertNotFound();
        $s = Siswa::factory()->create(['school_grade'=>'smp_7', 'nama'=>'MuridSatu', 'status'=>'active', 'is_active'=>true]);
        Siswa::factory()->create(['school_grade'=>'smp_7', 'nama'=>'MuridDua', 'status'=>'active', 'is_active'=>true]);
        $room = '/guru'.$path.'/ruang';
        $report = $this->actingAs($guru)->get('/guru'.$path)->assertOk()->assertSee('Ruang mengajar')->viewData('report');
        $person = collect($report['students'])->firstWhere('name', 'MuridSatu');
        $attendancePage = '/guru/kbm/presensi';
        $this->get($attendancePage)->assertOk()->assertSee('Belum ada presensi guru');
        DB::table('kbm_duties')->insert(['lesson_id'=>$lesson['id'], 'teacher_profile_id'=>$guru->teacherProfile->id,
            'guru_id'=>$guru->id, 'checked_in'=>'2027-01-04 19:30:00']);
        $save = $attendancePage.'/'.$lesson['id'];
        $record = $this->get($attendancePage)->assertSee('Keluar sekarang')->viewData('records')[0];
        $this->put($save, ['action'=>'out','version'=>$record['version']])->assertRedirect($attendancePage);
        $record = $this->get($attendancePage)->viewData('records')[0];
        $correction = ['action'=>'correct', 'version'=>$record['version'], 'in'=>'2027-01-04 19:35:00', 'out'=>'2027-01-04 20:35:00'];
        $this->put($save, $correction)->assertStatus(422)->assertSessionMissing('_old_input');
        $this->put($save, $correction+['reason'=>'Keluar terlambat'])->assertRedirect();
        $pending = $this->actingAs($admin)->get('/kbm/presensi')->assertSee('Setujui')->viewData('records')[0];
        $this->put('/kbm/presensi/'.$pending['history'][0]['id'], ['action'=>'approve','note'=>'Sesuai'])->assertRedirect();
        $record = $this->actingAs($guru)->get($attendancePage)->viewData('records')[0];
        $this->assertSame('2027-01-04 21:05:00', $record['original_out']);
        $this->assertSame($correction['out'], $record['out']);
        $this->post($room, ['_method'=>'PUT', '_token'=>csrf_token(), 'action'=>'delivery', 'grade'=>'smp_7', 'pos'=>'other',
            'percent'=>'75', 'handover'=>'PesanRahasia'])->assertRedirect();
        $attendance = ['action'=>'presence', 'student'=>$person['student'], 'status'=>'hadir'];
        $this->put($room, $attendance)->assertRedirect();
        $this->put($room, $attendance)->assertConflict();
        $score = ['action'=>'assessment', 'student'=>$person['student'], 'target'=>$person['ratings'][0]['target'], 'rating'=>'4'];
        $this->put($room, $score)->assertStatus(422);
        $this->put($room, $score + ['verified'=>'1'])->assertRedirect();
        $this->put('/guru'.$path.'/jurnal', ['realization_status'=>'terlaksana', 'notes'=>'PribadiGuru'])->assertRedirect();
        $this->get('/guru'.$path)->assertOk()->assertSee('PribadiGuru');
        $this->actingAs($admin)->get($path)->assertOk()->assertSee('PesanRahasia')->assertDontSee('PribadiGuru');
        $card = ['student'=>$person['student'],'date'=>'2027-01-04'];
        $this->post('/kbm/rapor',$card+['action'=>'draft'])->assertRedirect();
        $recap = '/kbm/rekap?'.http_build_query($card+['period'=>'semester']);
        $this->get($recap)->assertOk()->assertSee('Verifikasi dan kunci permanen')
            ->assertSee('Konteks terverifikasi')->assertSee('Belum ada bukti terverifikasi bertanggal');
        $this->actingAs($guru)->get('/guru'.$recap.'&window=all')->assertOk()->assertDontSee('Konteks terverifikasi')
            ->assertSee('Langkah berikutnya')->assertSee('Nilai 4/5')->assertSee('Saring pengingat')->assertDontSee('PribadiGuru');
        $this->actingAs($admin);
        $pamong = $this->staff('teacher');
        PamongPermission::create(['user_id'=>$pamong->id, 'menu_permissions'=>['rpp_journals'], 'crud_permissions'=>['rpp_journals'=>['view']]]);
        DB::table('pamong_siswa')->insert(['siswa_id'=>$s->id, 'pamong_id'=>$pamong->id]);
        $this->actingAs($pamong)->get('/kbm/rencana')->assertForbidden();
        $this->get($path)->assertOk()->assertSee('MuridSatu')->assertDontSee('MuridDua')->assertDontSee('PesanRahasia');
        DB::table('pamong_siswa')->update(['ended_at'=>now()]);
        $this->get($path)->assertNotFound();
        $this->actingAs($s, 'siswa')->get('/siswa'.$path)->assertForbidden();
        auth()->forgetGuards();
        $this->actingAs($s, 'siswa');
        auth()->shouldUse('web');
        $this->put('/siswa'.$path.'/jurnal', ['reflection'=>'MilikSaya', 'owner_id'=>1])->assertStatus(422)->assertSessionMissing('_old_input');
        $this->put('/siswa'.$path.'/jurnal', ['reflection'=>'MilikSaya'])->assertRedirect();
        $page = $this->get('/siswa'.$path)->assertOk()->assertSee('MilikSaya')->assertDontSee('PribadiGuru')
            ->assertDontSee('MuridDua')->assertDontSee('PesanRahasia')->assertSee('Nilai sesi: 4')->assertDontSee('Simpan nilai individu');
        $this->assertTrue($page->headers->hasCacheControlDirective('no-store'));
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
