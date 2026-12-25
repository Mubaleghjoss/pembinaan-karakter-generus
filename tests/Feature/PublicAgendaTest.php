<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Role;
use App\Http\Middleware\MaskPublicScan;
use Illuminate\Http\Request;
use App\Services\DeskAttendance;
use App\Services\EventPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PublicAgendaTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_post_routes_mask_the_result_and_remove_roster_identifiers(): void
    {
        foreach (['qr/scan','face-presensi/scan'] as $uri) {
            $request = Request::create('/'.$uri, 'POST', ['event_id'=>'42']);
            $this->assertContains(MaskPublicScan::class, app('router')->getRoutes()->match($request)->middleware());
            $response = app(MaskPublicScan::class)->handle($request, fn () => response()->json([
                'success'=>true, 'message'=>'Rahasia', 'student'=>['nama'=>'Rahasia','id'=>424242,'nis'=>'424242','status'=>'hadir'],
            ]));
            $this->assertSame('R***', $response->getData(true)['student']['nama']);
            $this->assertStringNotContainsString('Rahasia', $response->getContent());
            $this->assertStringNotContainsString('424242', $response->getContent());
        }
    }

    public function test_agenda_is_opt_in_allowlisted_and_month_browsing_keeps_live_choices(): void
    {
        $this->travelTo(now(DeskAttendance::ZONE)->setDate(2027, 1, 31)->setTime(18, 10));
        $role = Role::firstOrCreate(['name'=>'admin'], ['display_name'=>'Admin', 'permissions'=>[], 'is_active'=>true]);
        $actor = User::factory()->create(['role_id'=>$role->id]);
        $desk = app(DeskAttendance::class);
        foreach (['today','future','private','disabled','stale','cancelled'] as $title) {
            $id = (string) Str::uuid();
            DB::table('kbm_activities')->insert(['id'=>$id, 'type'=>$title === 'today' ? 'pkg_monthly' : 'extra_activity',
                'title'=>$title, 'date'=>$title === 'future' ? '2027-02-01' : '2027-01-31',
                'start_time'=>'18:00','end_time'=>'19:00','revision'=>1,'audiences'=>'["siswa","pamong"]']);
            $session = $desk->resolve('activity', $id);
            $desk->configure($session, ['version'=>$session['version'],'enabled'=>$title !== 'disabled',
                'public'=>$title !== 'private','methods'=>['manual','face'],'early'=>10,'late'=>5,'after_end'=>0], $actor->id);
            if ($title === 'today') {
                $today = app(EventPolicy::class)->resolve('activity', $id);
            } elseif ($title === 'stale') {
                DB::table('kbm_activities')->where('id', $id)->increment('revision');
            } elseif ($title === 'cancelled') {
                DB::table('kbm_activities')->where('id', $id)->update(['cancelled_at'=>now()]);
            }
        }
        $url = '/scan-presensi/agenda';
        $response = $this->getJson($url)->assertOk()->assertJsonCount(2, 'events')
            ->assertJsonPath('events.0.event_version', $today['version'])->assertJsonPath('events.0.methods', ['face'])
            ->assertJsonPath('events.0.open', $today['open']->getTimestampMs())->assertJsonPath('events.1.title', 'future');
        $this->assertEqualsCanonicalizing(['event_source','event_id','event_version','type','title','date','start','end',
            'open','cutoff','close','methods'], array_keys($response->json('events.0')));
        $this->getJson($url.'?month=2027-01')->assertOk()->assertJsonCount(1, 'events');
        $this->getJson($url.'?month=2027-02')->assertOk()->assertJsonCount(2, 'events');
        $this->getJson($url.'?month=2027-99')->assertUnprocessable();
        $this->getJson($url.'?month=2030-01')->assertUnprocessable();
    }
}
