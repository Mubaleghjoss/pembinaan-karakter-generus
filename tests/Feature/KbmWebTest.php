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
        $this->actingAs($other)->get('/guru/kbm?kalender=terbit')->assertOk()->assertSee('SMP')->assertDontSee('Buka sesi');
        $this->get('/guru'.$path)->assertNotFound();
        $this->put('/guru'.$path.'/ruang', ['action' => 'delivery'])->assertNotFound();
        $s = Siswa::factory()->create(['school_grade'=>'smp_7', 'nama'=>'MuridSatu', 'status'=>'active', 'is_active'=>true]);
        Siswa::factory()->create(['school_grade'=>'smp_7', 'nama'=>'MuridDua', 'status'=>'active', 'is_active'=>true]);
        $room = '/guru'.$path.'/ruang';
        $report = $this->actingAs($guru)->get('/guru'.$path)->assertOk()->assertSee('Ruang mengajar')->viewData('report');
        $person = collect($report['students'])->firstWhere('name', 'MuridSatu');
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
