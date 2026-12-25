<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Setting;
use App\Models\Siswa;
use App\Models\User;
use App\Services\DeskAttendance;
use App\Services\EventCapture;
use App\Services\EventPolicy;
use App\Services\FaceAttendanceService;
use App\Services\PamongQrService;
use App\Services\QrTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class EventCaptureTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Jakarta')->setDate(2027, 1, 4)->setTime(18, 10));
        $this->admin = $this->account('admin');
    }

    private function account(string $name): User
    {
        $role = Role::firstOrCreate(compact('name'), ['display_name'=>$name, 'permissions'=>[], 'is_active'=>true]);
        return User::factory()->create(['role_id'=>$role->id, 'status'=>'active', 'must_change_password'=>false]);
    }

    private function event(array $options = []): array
    {
        $id = (string) Str::uuid();
        DB::table('kbm_activities')->insert(['id'=>$id, 'type'=>'pkg_monthly', 'title'=>'Privat 123',
            'date'=>'2027-01-04','start_time'=>'18:00','end_time'=>'19:00','revision'=>1,'audiences'=>'["siswa","pamong"]']);
        $desk = app(DeskAttendance::class);
        $s = $desk->resolve('activity', $id);
        $desk->configure($s, $options + ['version'=>$s['version'],'enabled'=>1,'public'=>1,'methods'=>['manual','qr','face'],
            'early'=>10,'late'=>5,'after_end'=>0,'pamong_mode'=>'auto'], $this->admin->id);
        return app(EventPolicy::class)->resolve('activity', $id);
    }

    private function selector(array $s): array
    {
        return ['event_source'=>$s['source'],'event_id'=>$s['id'],'event_version'=>$s['version']];
    }

    private function token(Siswa|User $person): string
    {
        $student = $person instanceof Siswa;
        $prefix = $student ? 'PKG' : 'PKG-P';
        $token = $student ? app(QrTokenService::class)->generate($person) : app(PamongQrService::class)->generateToken($person);
        $signature = substr(hash_hmac('sha256', $person->id.$token, $student ? $person->qr_secret_salt : config('app.key')), 0, 16);
        return "$prefix|1|{$person->id}|$token|$signature";
    }

    public function test_no_private_stale_partial_or_implicit_selection(): void
    {
        $qr = ['token'=>$this->token(Siswa::factory()->create())];
        $private = $this->event(['public'=>0]);
        $this->postJson('/qr/scan', $qr + $this->selector($private))->assertNotFound()->assertDontSee('Privat 123');
        $this->postJson('/qr/scan', $qr + ['event_id'=>null])->assertStatus(422);
        $one = $this->event();
        $two = $this->event();
        $this->postJson('/qr/scan', $qr)->assertConflict();
        $this->postJson('/qr/scan', $qr + ['event_version'=>$two['version']] + $this->selector($one))->assertConflict();
        $this->travel(51)->minutes();
        $this->postJson('/qr/scan', $qr + $this->selector($one))->assertConflict();
        $this->assertDatabaseCount('presensi', 0);
        $this->assertDatabaseCount('desk_event_audit', 0);
    }

    public function test_signed_qr_for_both_audiences_never_checks_out_or_double_counts(): void
    {
        $student = Siswa::factory()->create();
        $teacher = $this->account('teacher');
        $other = $this->account('teacher');
        $first = $this->selector($this->event(['pamong_mode'=>'selected','pamong_ids'=>[$teacher->id]]));
        $second = $this->selector($this->event());
        $this->postJson('/qr/scan', $first + ['token'=>$this->token($other)])->assertForbidden();
        foreach (['student'=>$student,'pamong'=>$teacher] as $key=>$person) {
            $token = $this->token($person);
            $this->postJson('/qr/scan', $first + ['token'=>$token.'x'])->assertStatus(422);
            $this->postJson('/qr/scan', $first + compact('token'))->assertOk()->assertJsonPath($key.'.status', 'terlambat');
            $this->postJson('/qr/scan', $first + compact('token'))->assertConflict();
            $this->postJson('/qr/scan', $second + compact('token'))->assertOk();
        }
        foreach (['presensi','pamong_presensi'] as $table) {
            $this->assertDatabaseCount($table, 1);
            $this->assertDatabaseHas($table, ['jam_keluar'=>null]);
        }
        $this->assertDatabaseCount('desk_event_audit', 4);
    }

    public function test_manual_correction_requires_both_grants_and_updates_own_daily(): void
    {
        $teacher = $this->account('teacher');
        $other = $this->account('teacher');
        $s = $this->event(['public'=>0,'officers'=>[$teacher->id=>['manual'], $other->id=>['manual','correct']]]);
        $capture = app(EventCapture::class);
        $capture->manual($s,'pamong',$teacher->id,'alfa',$teacher,'');
        $this->assertDatabaseHas('pamong_presensi', ['status'=>'alpha','jam_masuk'=>null]);
        try {
            $capture->manual($s,'pamong',$teacher->id,'hadir',$teacher,'Salah',true);
            $this->fail('Correction without grant');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $capture->manual($s,'pamong',$teacher->id,'hadir',$other,'Salah',true);
        $this->assertDatabaseHas('pamong_presensi', ['status'=>'hadir','verified_by'=>$other->id]);
        $this->assertDatabaseHas('desk_event_audit', ['action'=>'correct','old_status'=>'alfa','status'=>'hadir','note'=>'Salah']);
        $this->assertDatabaseCount('desk_pamong_entries', 1);
    }

    public function test_face_enforces_location_and_records_each_matching_subject(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        foreach (['enabled_siswa'=>'1','enabled_pamong'=>'1','center_lat'=>'-6.2','center_lng'=>'106.6',
            'radius_value'=>'200','radius_unit'=>'meter','max_accuracy_meters'=>'150'] as $key=>$value) {
            Setting::set('face_attendance_'.$key, $value, 'face_attendance');
        }
        $proof = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+sLukAAAAASUVORK5CYII=';
        $selector = $this->selector($this->event());
        foreach (['student'=>Siswa::factory()->create(),'pamong'=>$this->account('teacher')] as $key=>$person) {
            $descriptor = array_fill(0, 64, $key === 'student' ? 0.1 : 0.9);
            $profile = app(FaceAttendanceService::class)->enroll($person, $descriptor, $proof, null);
            $body = $selector + ['descriptor'=>$descriptor,'proof_image'=>$proof,
                'location'=>['lat'=>-6.2,'lng'=>106.6,'accuracy_meters'=>9999]];
            $this->postJson('/face-presensi/scan', $body)->assertStatus(422);
            $body['location']['accuracy_meters'] = 10;
            $this->postJson('/face-presensi/scan', $body)->assertOk()->assertJsonPath($key.'.method','face');
            $this->assertNotNull($profile->refresh()->last_used_at);
        }
        $this->assertDatabaseCount('desk_event_audit', 2);
        $files = Storage::disk('local')->allFiles('event-proofs');
        $this->assertCount(2, $files);
        $this->assertSame(base64_decode(explode(',', $proof)[1]), \Illuminate\Support\Facades\Crypt::decryptString(Storage::disk('local')->get($files[0])));
        $this->assertEmpty(Storage::disk('public')->allFiles('face-attendance/proofs'));
    }
}
