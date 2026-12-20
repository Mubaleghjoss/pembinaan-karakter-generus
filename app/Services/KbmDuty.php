<?php

namespace App\Services;

use App\Models\ScheduleReminder;
use App\Models\TeacherProfile;
use App\Models\TeacherScheduleSession;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class KbmDuty
{
    public function detail(TeacherScheduleSession $row, ?int $profile, int $actor): array
    {
        $records = DB::table('kbm_duties')->where('lesson_id', $row->uuid)
            ->when($profile, fn ($q) => $q->where('teacher_profile_id', $profile)->where('guru_id', $actor))->get()
            ->map(fn ($d) => ['teacher'=>KbmGroups::teacherKey($d->teacher_profile_id), 'in'=>$d->checked_in,
                'out'=>$d->checked_out, 'seconds'=>$d->checked_out ? strtotime($d->checked_out)-strtotime($d->checked_in) : null]);
        $data = ['records'=>$records->all()];
        if (!$profile) {
            $data['main'] = $row->mainAssignment() ? KbmGroups::teacherKey($row->mainAssignment()->teacher_profile_id) : null;
            $data['choices'] = TeacherProfile::eligible()->get()->filter(fn ($t) => $t->canServeRole('main'))
                ->map(fn ($t) => ['teacher'=>KbmGroups::teacherKey($t->id), 'name'=>$t->publicDisplayName()])->values()->all();
        }
        return $data;
    }

    public function punch(TeacherScheduleSession $row, int $profile, int $actor, string $action): array
    {
        $now = now('Asia/Jakarta');
        $key = ['lesson_id'=>$row->uuid, 'teacher_profile_id'=>$profile];
        $open = DB::table('kbm_duties')->where('teacher_profile_id',$profile)->whereNull('checked_out')->lockForUpdate()->first();
        if ($action === 'in') {
            $date = $row->session_date->toDateString();
            $time = $now->format('H:i:s');
            abort_if($open || DB::table('kbm_duties')->where($key)->exists() || $date !== $now->toDateString()
                || $time < KbmPlanner::clock($row->start_time) || $time >= KbmPlanner::clock($row->end_time), 409, 'Di luar sesi atau sudah masuk.');
            abort_if(DB::table('kbm_duties')->where('teacher_profile_id', $profile)->where('checked_out', '>', $now)->lockForUpdate()->first(), 409, 'Tugas bertabrakan.');
            DB::table('kbm_duties')->insert($key + ['guru_id'=>$actor,'checked_in'=>$now]);
        } else {
            abort_unless($open && $open->lesson_id === $row->uuid && (int)$open->guru_id === $actor
                && $open->checked_in < $now->toDateTimeString(), 409, 'Tidak ada tugas terbuka yang sesuai.');
            abort_if(substr($open->checked_in, 0, 10) !== $now->toDateString()
                || DB::table('kbm_duty_corrections')->where('pending_duty_id', $open->id)->lockForUpdate()->first(),
                409, 'Periksa koreksi di Presensi guru untuk tugas hari sebelumnya atau pengajuan tertunda.');
            app(KbmAttendance::class)->noOverlap($open, $open->checked_in, $now->toDateTimeString());
            DB::table('kbm_duties')->where('id',$open->id)->update(['checked_out'=>$now]);
        }
        return $this->detail($row, $profile, $actor);
    }

    public function change(array $rows, array $input, int $actor): void
    {
        $teachers = TeacherProfile::eligible()->with('user')->orderBy('id')->lockForUpdate()->get()
            ->keyBy(fn ($t) => KbmGroups::teacherKey($t->id));
        $changes = [];
        foreach ($rows as $i=>$row) {
            $main = $row->mainAssignment();
            $expected = $i ? $input['teacher'] : $input['main'];
            $teacher = $teachers->get($i ? $input['main'] : $input['teacher']);
            $date = $row->session_date->toDateString();
            $start = KbmPlanner::clock($row->start_time);
            $end = KbmPlanner::clock($row->end_time);
            abort_unless($main && $row->assignments->where('role','main')->count() === 1
                && KbmGroups::teacherKey($main->teacher_profile_id) === $expected && $teacher
                && !$row->assignments->contains('teacher_profile_id',$teacher->id)
                && !$main->requests()->exists() && $date.' '.$start > now('Asia/Jakarta')->toDateTimeString(), 409, 'Sesi sudah dimulai atau penugasan berubah.');
            foreach (['kbm_duties','kbm_assessments','kbm_deliveries','kbm_journals'] as $table) {
                abort_if(DB::table($table)->where('lesson_id',$row->uuid)->exists(), 409, 'Sudah ada kegiatan.');
            }
            $levels = array_map(fn ($g) => substr($g,0,3), KbmGroups::grades($row->rombel));
            abort_unless($teacher->canServeRole('main') && (!$teacher->user_id || ($teacher->user?->isActive() && !$teacher->user->isLocked()))
                && !array_diff($levels,$teacher->rombels ?? []) && in_array(strtolower($row->session_date->englishDayOfWeek),$teacher->available_nights ?? [],true), 409, 'Guru tidak tersedia.');
            $load = 0;
            $month = $row->session_date->copy()->startOfMonth();
            $other = TeacherScheduleSession::where('status','scheduled')->where('session_date','>=',$month->toDateString())
                ->where('session_date','<',$month->copy()->addMonth()->toDateString())->with(['assignments'=>fn ($q) => $q->lockForUpdate()])->lockForUpdate()->get();
            foreach ($other as $s) {
                foreach ($s->assignments as $a) {
                    if ($a->teacher_profile_id != $teacher->id || $a->confirmation_status === 'declined'
                        || (isset($rows[1]) && $a->id === $rows[1-$i]->mainAssignment()?->id)) {
                        continue;
                    }
                    $load++;
                    abort_if($date === $s->session_date->toDateString() && KbmPlanner::clock($s->start_time) < $end
                        && KbmPlanner::clock($s->end_time) > $start, 409, 'Jadwal bentrok.');
                }
            }
            abort_if($teacher->monthly_limit && $load >= $teacher->monthly_limit,409,'Batas bulanan tercapai.');
            foreach (ScheduleReminder::where('source_type',ScheduleReminder::SOURCE_MATERI_RPP)->where('is_active',true)->whereDate('start_date',$date)->lockForUpdate()->get() as $event) {
                abort_if($teacher->user_id && ($event->source_payload['teacher_user_id'] ?? null) == $teacher->user_id
                    && KbmPlanner::clock($event->getRawOriginal('start_time') ?: '00:00') < $end
                    && KbmPlanner::clock($event->getRawOriginal('end_time') ?: '23:59') > $start,409,'Bentrok RPP.');
            }
            $changes[] = [$row,$main,$teacher];
        }
        foreach ($changes as $i=>[$row,$main,$teacher]) {
            abort_if($row->session_date->toDateString().' '.KbmPlanner::clock($row->start_time) <= now('Asia/Jakarta')->toDateTimeString(),409,'Sesi sudah dimulai.');
            DB::table('kbm_replacements')->insert(['lesson_id'=>$row->uuid,'swap_with'=>$rows[1-$i]->uuid ?? null,
                'previous_state'=>Crypt::encrypt(\Illuminate\Support\Arr::except($main->getAttributes(),['confirmation_token_hash','confirmation_token_encrypted'])),
                'previous_profile'=>$main->teacher_profile_id,'new_profile'=>$teacher->id,'admin_id'=>$actor,
                'reason'=>Crypt::encryptString($input['reason']),'created_at'=>now()]);
            $token = Str::random(64);
            $main->updateQuietly(['teacher_profile_id'=>$teacher->id,'assigned_by'=>$actor,'is_locked'=>true,
                'confirmation_status'=>'pending','confirmation_token_hash'=>hash('sha256',$token),
                'confirmation_token_encrypted'=>Crypt::encryptString($token),'confirmed_at'=>null,'confirmation_note'=>null,
                'confirmation_requested_at'=>null,'h3_whatsapp_opened_at'=>null,'h3_whatsapp_sent_at'=>null,
                'h1_whatsapp_opened_at'=>null,'h1_whatsapp_sent_at'=>null,'overload_reason'=>null]);
        }
    }
}
