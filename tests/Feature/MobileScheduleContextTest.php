<?php

namespace Tests\Feature;

use App\Models\{AttendanceSchedule, Presensi, Siswa};
use App\Services\MobileNotificationService as Inbox;
use Illuminate\Support\Facades\DB;

class MobileScheduleContextTest extends MobileNotificationTest
{
    private const BASE = '/api/v1/notifications/context/';

    private function account(Siswa $student, string $role = 'ortu'): static
    {
        app('auth')->forgetGuards();
        return $this->withToken($student->createToken('test', [$role])->plainTextToken);
    }

    public function test_presence_requires_exact_current_child_record_and_parent_token(): void
    {
        config(['fcm.events' => true]);
        $this->travelTo(today()->setTime(10, 0));
        $s = Siswa::factory()->create(['ortu_username' => 'family']);
        $other = Siswa::factory()->create(['ortu_username' => 'other']);
        $record = Presensi::create(['siswa_id' => $s->id, 'tanggal' => today(), 'jam_masuk' => now(), 'status' => 'hadir']);
        $url = self::BASE.'attendance_record/'.$record->id;
        $this->account($s)->getJson($url)->assertOk()->assertExactJson(['data' => [
            'type' => 'attendance_record', 'id' => $record->id, 'detail' => 'Hadir · '.today()->format('d/m/Y').' · Masuk 10:00',
        ]]);
        $this->getJson(self::BASE.'attendance_record/'.($record->id + 1))->assertNotFound();
        $this->account($other)->getJson($url.'?account_id='.$s->id)->assertNotFound();
        $this->account($s, 'siswa')->getJson($url)->assertNotFound();
        $this->travel(1)->day();
        $this->account($s)->getJson($url)->assertNotFound();
    }

    public function test_schedule_context_does_not_read_mark_and_requires_live_inbox(): void
    {
        config(['fcm.events' => true]);
        $this->travelTo(today()->setTime(10, 0));
        $s = Siswa::factory()->create(['ortu_username' => 'family']);
        $schedule = AttendanceSchedule::create(['name' => 'Test', 'is_active' => true, 'target_audience' => 'siswa',
            'open_time' => '10:30', 'late_threshold' => '10:40', 'close_time' => '11:00', 'start_date' => today(), 'end_date' => today()]);
        $url = self::BASE.'attendance_schedule/'.$schedule->id;
        $row = DB::table(Inbox::INBOX)->where('account_role', 'ortu')->where('category', 'attendance');
        $before = $row->sole();
        $this->account($s)->getJson($url)->assertOk()->assertJsonPath('data.id', $schedule->id)
            ->assertJsonPath('data.type', 'attendance_schedule')->assertSee('10:30');
        $this->assertEquals($before, $row->sole());
        $row->update(['deleted_at' => now()]);
        $this->getJson($url)->assertNotFound();
        $row->update(['deleted_at' => null]);
        DB::table('mobile_domain_events')->where('event_hash', $before->event_hash)->update(['expires_at' => now()]);
        $this->getJson($url)->assertNotFound();
    }
}
