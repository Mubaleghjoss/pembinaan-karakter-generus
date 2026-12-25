<?php

namespace App\Services;

use App\Models\Siswa;
use App\Models\TeacherScheduleSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DeskAttendance
{
    public const ZONE = 'Asia/Jakarta';
    public const METHODS = ['manual'=>'Manual petugas', 'qr'=>'QR Generus', 'face'=>'Wajah'];

    // Call inside a transaction. Serialize edits and scans on the source, including first activation.
    public function resolve(string $source, string $id): array
    {
        if ($source === 'activity') {
            abort_unless(Str::isUuid($id), 404);
            $row = DB::table('kbm_activities')->where('id', strtolower($id))->lockForUpdate()->first();
            abort_unless($row && in_array($row->type, ['pkg_monthly', 'extra_activity'], true), 404);
            $title = $row->title;
            $date = $row->date;
            $grades = $row->grade === null ? null : array_intersect(KbmTargets::GRADES, [$row->grade]);
            $audiences = json_decode($row->audiences, true, flags: JSON_THROW_ON_ERROR);
            $studentsAllowed = in_array('siswa', $audiences, true);
            $pamongAllowed = in_array('pamong', $audiences, true);
            $available = !$row->cancelled_at && ($studentsAllowed || $pamongAllowed) && $grades !== [];
            $identity = [$row->revision, $row->audiences, $row->grade, $row->cancelled_at];
        } else {
            abort_unless($source === 'kbm' && (string) (int) $id === $id && (int) $id > 0, 404);
            $row = TeacherScheduleSession::whereKey($id)->lockForUpdate()->firstOrFail();
            $period = $row->period()->lockForUpdate()->firstOrFail();
            $lesson = DB::table('kbm_lessons')->where('session_id', $row->id)->lockForUpdate()->first();
            $legacy = !$lesson && in_array($row->rombel, ['smp', 'sma'], true)
                && $row->assignments()->where('role', 'main')->where('confirmation_status', '!=', 'declined')->lockForUpdate()->first();
            $studentsAllowed = $pamongAllowed = true;
            $title = 'KBM '.strtoupper($row->rombel);
            $date = $row->session_date->toDateString();
            $grades = KbmGroups::grades($row->rombel);
            $available = $period->status === 'published' && $row->status === 'scheduled' && $grades && ($lesson || $legacy);
            $identity = [$row->period_id, $lesson?->id, $row->rombel, $row->getRawOriginal('updated_at')];
        }
        $id = (string) $row->id;
        $location = (string) ($row->location ?? '');
        $key = $source.':'.$id;
        $rule = DB::table('desk_attendance_rules')->where('source_key', $key)->lockForUpdate()->first();
        abort_unless($available || $rule, 404);
        $start = CarbonImmutable::parse($date.' '.KbmPlanner::clock($row->start_time), self::ZONE);
        $end = CarbonImmutable::parse($date.' '.KbmPlanner::clock($row->end_time), self::ZONE);
        $available = $available && $end->gt($start);
        $fingerprint = hash('sha256', json_encode([$key, $identity, $start, $end, $available], JSON_THROW_ON_ERROR));
        $version = hash('sha256', $fingerprint.':'.($rule?->revision ?? 0));
        $stale = $rule && $rule->fingerprint !== $fingerprint;
        $enabled = $available && !$stale && $rule?->enabled;
        $methods = $rule ? json_decode($rule->methods, true, 512, JSON_THROW_ON_ERROR) : ['manual'];
        $open = $start->subMinutes($rule?->early ?? 30);
        $cutoff = $start->addMinutes($rule?->late ?? 15);
        $close = $end->addMinutes($rule?->after_end ?? 0);
        // An override belongs only to this rule revision. Never resume the original
        // public window after an early close followed by a short staff reopening.
        $staffOnly = !empty($rule->closed_by_staff);
        if ($staffOnly && !empty($rule->reopened_until)) {
            $close = CarbonImmutable::parse($rule->reopened_until, self::ZONE);
        }
        $now = CarbonImmutable::now(self::ZONE);
        $live = $enabled && (!$staffOnly || !empty($rule->reopened_until)) && $now->betweenIncluded($open, $close);
        $closed = $enabled && !$live && ($staffOnly || $now->gt($close));
        return compact('source','id','key','title','date','grades','available','start','end','rule','fingerprint',
            'version','stale','enabled','methods','open','cutoff','close','live','closed','staffOnly','location','studentsAllowed','pamongAllowed');
    }

    public function roster(array $session)
    {
        return Siswa::active()->when(!$session['studentsAllowed'], fn ($q) => $q->whereIn('id', []))
            ->when($session['grades'] !== null, fn ($q) => $q->whereIn('school_grade', $session['grades']));
    }

    public function configure(array $session, array $input, int $actor): void
    {
        abort_unless($session['available'] && $session['version'] === $input['version'], 409, 'Jadwal berubah. Muat ulang halaman.');
        $start = $session['start'];
        $close = $session['end']->addMinutes((int) $input['after_end']);
        abort_if(!$start->subMinutes((int) $input['early'])->isSameDay($close)
            || $start->addMinutes((int) $input['late'])->gt($close), 422, 'Waktu harus dalam satu hari dan batas terlambat tidak boleh melewati penutupan.');
        $rule = $session['rule'];
        $mode = $session['pamongAllowed'] ? ($input['pamong_mode'] ?? $rule?->pamong_mode ?? 'auto') : 'none';
        abort_if(!$session['studentsAllowed'] && $mode === 'none' && $input['enabled'], 422, 'Pilih peserta Pamong.');
        DB::table('desk_attendance_rules')->updateOrInsert(['source_key'=>$session['key']], [
            'is_public'=>(bool) ($input['public'] ?? $rule?->is_public ?? false),
            'pamong_mode'=>$mode,
            'pamong_ids'=>$mode === 'selected' ? json_encode($input['pamong_ids'] ?? json_decode($rule?->pamong_ids ?? '[]', true), JSON_THROW_ON_ERROR) : null,
            'officers'=>json_encode($input['officers'] ?? json_decode($rule?->officers ?? '[]', true), JSON_THROW_ON_ERROR),
            'fingerprint'=>$session['fingerprint'], 'enabled'=>(bool) $input['enabled'],
            'closed_by_staff'=>false, 'reopened_until'=>null,
            'early'=>$input['early'], 'late'=>$input['late'], 'after_end'=>$input['after_end'],
            'methods'=>json_encode($input['methods'], JSON_THROW_ON_ERROR), 'admin_id'=>$actor,
            'revision'=>($rule?->revision ?? 0) + 1, 'created_at'=>$rule?->created_at ?? now(), 'updated_at'=>now(),
        ]);
    }
}
