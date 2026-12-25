<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Siswa;
use App\Models\User;
use App\Services\DeskAttendance;
use App\Services\EventPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DeskEventTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now(DeskAttendance::ZONE)->setDate(2027, 1, 4)->setTime(18, 10));
        $this->admin = $this->account('admin');
        $this->staff = $this->account('teacher');
    }

    private function account(string $name): User
    {
        $role = Role::firstOrCreate(compact('name'), ['display_name'=>$name,'permissions'=>[],'is_active'=>true]);
        return User::factory()->create(['role_id'=>$role->id,'status'=>'active','must_change_password'=>false]);
    }

    private function event(array $flags, string $title = 'Acara uji'): array
    {
        $id = (string) Str::uuid();
        DB::table('kbm_activities')->insert(['id'=>$id,'type'=>'pkg_monthly','title'=>$title,'date'=>'2027-01-04',
            'start_time'=>'18:00','end_time'=>'19:00','revision'=>1,'audiences'=>'["siswa","pamong"]']);
        $desk = app(DeskAttendance::class);
        $event = $desk->resolve('activity', $id);
        $desk->configure($event, ['version'=>$event['version'],'enabled'=>1,'public'=>1,'methods'=>['manual','qr','face'],
            'early'=>10,'late'=>5,'after_end'=>0,'pamong_mode'=>'auto', 'officers'=>$flags ? [$this->staff->id=>$flags] : []], $this->admin->id);
        return $this->selector($id);
    }

    private function selector(string $id): array
    {
        $s = app(EventPolicy::class)->resolve('activity', $id);
        return ['source'=>'activity','id'=>$id,'version'=>$s['version']];
    }

    public function test_scope_and_minimal_payload(): void
    {
        $one = $this->event(['qr']);
        $two = $this->event([], 'Rahasia lain');
        $person = Siswa::factory()->create(['nama'=>'Nama tersembunyi']);
        $this->getJson(route('desk.events'))->assertUnauthorized();
        $this->actingAs($this->staff)->get(route('desk.events'))->assertOk()->assertSee('Acara uji')->assertDontSee('Rahasia lain');
        $this->get(route('desk.event', $two))->assertForbidden()->assertDontSee('Rahasia lain');
        $this->get(route('desk.event', $one))->assertOk()->assertDontSee($person->nama)->assertDontSee('Ekspor XLSX');
        $this->getJson(route('desk.event.monitor', $one))->assertOk()->assertDontSee($person->nama)->assertDontSee('officers');
        $this->getJson(route('desk.event.monitor', $two))->assertForbidden();
        $this->getJson(route('desk.event.export', $one + ['format'=>'xlsx']))->assertForbidden();
        $this->postJson(route('desk.event.capture', ['method'=>'face']), $one)->assertForbidden();
        $this->postJson(route('desk.event.capture', ['method'=>'manual']), $one)->assertForbidden();
        $this->postJson(route('desk.event.window', ['action'=>'close']), $one + ['note'=>'Tes'])->assertForbidden();
        $this->post(route('desk.event.capture', ['method'=>'qr']), $one + ['qr'=>'invalid-secret'])->assertStatus(422)
            ->assertDontSee('invalid-secret')->assertSessionMissing('_old_input');
        $this->actingAs($this->admin)->get(route('desk.event', $two))->assertOk()->assertSee($person->nama);
    }

    public function test_reopen_is_temporary_private_versioned_and_local_to_one_event(): void
    {
        Siswa::factory()->create();
        $one = $this->event(['reopen']);
        $two = $this->event(['reopen']);
        $this->actingAs($this->staff);
        $url = fn ($action) => route('desk.event.window', compact('action'));
        $this->postJson($url('close'), $one + ['note'=>'Selesai'])->assertOk();
        $this->postJson($url('reopen'), $one + ['note'=>'Perbaikan'])->assertConflict();
        $closed = $this->selector($one['id']);
        $this->getJson(route('desk.event.monitor', $closed))->assertJsonPath('counts.Generus.Alfa', 1);
        $this->postJson($url('reopen'), $closed + ['note'=>'Perbaikan'])->assertOk();
        $policy = app(EventPolicy::class);
        $s = $policy->resolve('activity', $one['id']);
        $this->assertTrue($s['live']);
        $this->assertFalse($s['public']);
        $this->travel(16)->minutes();
        $this->assertFalse($policy->resolve('activity', $one['id'])['live']);
        $this->assertTrue($policy->resolve('activity', $two['id'])['live']);
        $this->assertDatabaseCount('desk_event_audit', 2);
        $this->assertDatabaseCount('presensi', 0);
        $this->travel(1)->day();
        $this->postJson($url('reopen'), $this->selector($one['id']) + ['note'=>'Besok'])->assertConflict();
    }

    public function test_unique_daily_totals_corrections_and_exports(): void
    {
        $student = Siswa::factory()->create();
        Siswa::factory()->create();
        $one = $this->event(['manual','correct','export']);
        $two = $this->event(['manual']);
        $this->actingAs($this->staff);
        $url = route('desk.event.capture', ['method'=>'manual']);
        $present = ['kind'=>'siswa','subject_id'=>$student->id,'status'=>'hadir'];
        $this->postJson($url, $one + $present)->assertOk();
        $this->postJson($url, $two + $present)->assertOk();
        $this->postJson($url, $two + $present + ['correct'=>1,'note'=>'Tes'])->assertForbidden();
        $this->get(route('desk.events'))->assertViewHas('students', 1);
        $pamong = ['kind'=>'pamong','subject_id'=>$this->staff->id];
        $this->postJson($url, $one + $pamong + ['status'=>'izin'])->assertOk();
        $monitor = route('desk.event.monitor', $one);
        $this->getJson($monitor)->assertJsonPath('counts.Pamong.Izin', 1);
        $this->postJson($url, $one + $pamong + ['status'=>'sakit','correct'=>1])->assertStatus(422);
        $this->postJson($url, $one + $pamong + ['status'=>'sakit','correct'=>1,'note'=>'Konfirmasi'])->assertOk();
        $this->travel(51)->minutes();
        $this->getJson($monitor)->assertJsonPath('counts.Pamong.Izin', 0)->assertJsonPath('counts.Pamong.Sakit', 1)
            ->assertJsonPath('counts.Generus.Alfa', 1)->assertJsonPath('counts.Generus.Belum', 0);
        $this->get(route('desk.event.export', $one + ['format'=>'pdf']))->assertOk()->assertHeader('Content-Type','application/pdf');
        $xlsx = $this->get(route('desk.event.export', $one + ['format'=>'xlsx']))->assertOk();
        $this->assertStringStartsWith('PK', $xlsx->streamedContent());
    }
}
