<?php

namespace App\Services;

use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class KbmAttendance
{
    private function duties()
    {
        return DB::table('kbm_duties as d')
            ->leftJoin('kbm_lessons as l', 'l.id', '=', 'd.lesson_id')
            ->leftJoin('teacher_schedule_sessions as s', 's.id', '=', 'l.session_id')
            ->select('d.*', 's.session_date', 's.start_time', 's.end_time');
    }

    private function window(object $d): array
    {
        if (!$d->session_date || !$d->start_time || !$d->end_time) {
            return [null, null];
        }
        $date = substr($d->session_date, 0, 10).' ';
        return [$date.KbmPlanner::clock($d->start_time), $date.KbmPlanner::clock($d->end_time)];
    }

    private function version(object $d, ?object $last): string
    {
        return hash_hmac('sha256', json_encode([$d, $last?->uuid, $last?->status], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function listing(?int $profile, int $actor, int $page): array
    {
        $rows = $this->duties()->when($profile, fn ($q) => $q->where('d.teacher_profile_id', $profile)->where('d.guru_id', $actor))
            ->selectSub(DB::table('kbm_duty_corrections')->select('id')->whereColumn('pending_duty_id', 'd.id'), 'pending')
            ->orderByDesc('pending')->orderByRaw('case when d.checked_out is null then 0 else 1 end')
            ->orderByDesc('d.id')->simplePaginate(25, ['*'], 'page', $page);
        $history = DB::table('kbm_duty_corrections')->whereIn('duty_id', $rows->pluck('id'))->orderByDesc('id')->get()->groupBy('duty_id');
        $teachers = TeacherProfile::whereIn('id', $rows->pluck('teacher_profile_id'))->get()->keyBy('id');
        $records = [];
        foreach ($rows as $d) {
            unset($d->pending);
            $events = $history->get($d->id, collect())->filter(fn ($e) => $e->guru_id == $d->guru_id
                && $e->teacher_profile_id == $d->teacher_profile_id && $e->lesson_id === $d->lesson_id)->values();
            $original = $events->last(fn ($e) => $e->status === 'approved');
            [$start, $end] = $this->window($d);
            $records[] = [
                'lesson'=>$d->lesson_id, 'teacher'=>KbmGroups::teacherKey($d->teacher_profile_id),
                'name'=>$teachers->get($d->teacher_profile_id)?->publicDisplayName(),
                'start'=>$start, 'end'=>$end, 'version'=>$this->version($d, $events->first()),
                'in'=>$d->checked_in, 'out'=>$d->checked_out,
                'original_in'=>$original ? $original->before_in : $d->checked_in,
                'original_out'=>$original ? $original->before_out : $d->checked_out,
                'history'=>$events->map(fn ($e) => [
                    'id'=>$e->uuid, 'status'=>$e->status, 'before_in'=>$e->before_in, 'before_out'=>$e->before_out,
                    'in'=>$e->proposed_in, 'out'=>$e->proposed_out, 'reason'=>Crypt::decryptString($e->reason),
                    'requested_at'=>$e->requested_at, 'reviewed_at'=>$e->reviewed_at,
                    'note'=>$e->note ? Crypt::decryptString($e->note) : null,
                ])->all(),
            ];
        }
        return ['records'=>$records, 'page'=>$page, 'more'=>$rows->hasMorePages()];
    }

    public function submit(User $actor, string $lesson, array $input): array
    {
        return DB::transaction(function () use ($actor, $lesson, $input) {
            $profile = $actor->teacherProfile->id;
            TeacherProfile::whereKey($profile)->where('user_id', $actor->id)->where('is_active', true)->lockForUpdate()->firstOrFail();
            $d = $this->duties()->where('d.teacher_profile_id', $profile)->where('d.guru_id', $actor->id)
                ->where('d.lesson_id', $lesson)->lockForUpdate()->first();
            abort_unless($d, 404);
            $last = DB::table('kbm_duty_corrections')->where('duty_id', $d->id)->latest('id')->lockForUpdate()->first();
            abort_if($last?->status === 'pending' || !hash_equals($this->version($d, $last), $input['version']), 409, 'Presensi berubah atau menunggu keputusan.');
            $now = now('Asia/Jakarta')->toDateTimeString();
            if ($input['action'] === 'out') {
                abort_if($d->checked_out || $d->checked_in >= $now || substr($d->checked_in, 0, 10) !== substr($now, 0, 10), 409, 'Ajukan koreksi untuk tugas hari sebelumnya.');
                $this->noOverlap($d, $d->checked_in, $now);
                DB::table('kbm_duties')->where('id', $d->id)->update(['checked_out'=>$now]);
                return ['status'=>'closed', 'out'=>$now];
            }
            $this->check($d, $input['in'], $input['out'], $now);
            $id = (string) Str::uuid();
            DB::table('kbm_duty_corrections')->insert([
                'uuid'=>$id, 'duty_id'=>$d->id, 'pending_duty_id'=>$d->id, 'lesson_id'=>$d->lesson_id,
                'teacher_profile_id'=>$profile, 'guru_id'=>$actor->id, 'before_in'=>$d->checked_in, 'before_out'=>$d->checked_out,
                'proposed_in'=>$input['in'], 'proposed_out'=>$input['out'], 'reason'=>Crypt::encryptString($input['reason']),
                'requested_at'=>$now, 'status'=>'pending',
            ]);
            return ['id'=>$id, 'status'=>'pending'];
        }, 3);
    }

    public function review(int $admin, string $id, array $input): array
    {
        return DB::transaction(function () use ($admin, $id, $input) {
            $hint = DB::table('kbm_duty_corrections')->where('uuid', $id)->first();
            abort_unless($hint, 404);
            $teacher = TeacherProfile::whereKey($hint->teacher_profile_id)->lockForUpdate()->first();
            $d = $this->duties()->where('d.id', $hint->duty_id)->lockForUpdate()->first();
            $e = DB::table('kbm_duty_corrections')->where('uuid', $id)->lockForUpdate()->first();
            abort_if($admin == $e->guru_id, 403);
            abort_unless($e->status === 'pending' && $e->pending_duty_id == $e->duty_id, 409, 'Sudah diputuskan.');
            $now = now('Asia/Jakarta')->toDateTimeString();
            $status = 'rejected';
            if ($input['action'] === 'approve') {
                abort_unless($teacher?->is_active && $teacher->user_id == $e->guru_id && $d && $d->lesson_id === $e->lesson_id
                    && $d->teacher_profile_id == $e->teacher_profile_id && $d->guru_id == $e->guru_id
                    && $d->checked_in === $e->before_in && $d->checked_out === $e->before_out, 409, 'Presensi atau pemilik berubah.');
                $this->check($d, $e->proposed_in, $e->proposed_out, $now);
                $changed = DB::table('kbm_duties')->where('id', $e->duty_id)
                    ->where('teacher_profile_id', $e->teacher_profile_id)->where('guru_id', $e->guru_id)
                    ->where('lesson_id', $e->lesson_id)->where('checked_in', $e->before_in)
                    ->where('checked_out', $e->before_out)
                    ->update(['checked_in'=>$e->proposed_in, 'checked_out'=>$e->proposed_out]);
                abort_unless($changed === 1, 409, 'Presensi atau pemilik berubah.');
                $status = 'approved';
            }
            $decided = DB::table('kbm_duty_corrections')->where('id', $e->id)
                ->where('status', 'pending')->where('pending_duty_id', $e->duty_id)
                ->update([
                    'status'=>$status, 'pending_duty_id'=>null, 'admin_id'=>$admin, 'reviewed_at'=>$now,
                    'note'=>Crypt::encryptString($input['note']),
                ]);
            abort_unless($decided === 1, 409, 'Sudah diputuskan.');
            return compact('id', 'status');
        }, 3);
    }

    private function check(object $d, string $in, string $out, string $now): void
    {
        [$start, $end] = $this->window($d);
        abort_unless($start && $start <= $in && $in < $out && $out <= $end && $out <= $now
            && ($in !== $d->checked_in || $out !== $d->checked_out), 409, 'Periksa perubahan waktu, batas sesi, dan waktu sekarang.');
        $this->noOverlap($d, $in, $out);
    }

    public function noOverlap(object $d, string $in, string $out): void
    {
        abort_if(DB::table('kbm_duties')->where('teacher_profile_id', $d->teacher_profile_id)->where('id', '!=', $d->id)
            ->where('checked_in', '<', $out)->where(fn ($q) => $q->whereNull('checked_out')->orWhere('checked_out', '>', $in))
            ->lockForUpdate()->first(), 409, 'Waktu bertabrakan dengan tugas lain.');
    }
}
