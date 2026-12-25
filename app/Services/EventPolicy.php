<?php

namespace App\Services;

use App\Models\TeacherScheduleSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final class EventPolicy
{
    public const FLAGS = ['manual'=>'Manual', 'qr'=>'QR', 'face'=>'Wajah', 'correct'=>'Koreksi', 'export'=>'Ekspor', 'reopen'=>'Buka ulang'];

    public function __construct(private DeskAttendance $desk) {}

    private function accounts(bool $pamong = false)
    {
        $roles = $pamong ? [User::ROLE_TEACHER] : User::attendanceRoleNames();
        return User::where('status', 'active')->whereHas('role', fn ($q) => $q->where('is_active', true)->whereIn('name', $roles));
    }

    public function choices(): array
    {
        $staff = $this->accounts()->with('role')->orderBy('name')->get(['id','name','role_id']);
        return ['staff'=>$staff, 'mentors'=>$staff->filter(fn ($user) => $user->isTeacher())];
    }

    // Capture callers must resolve inside the same transaction as their write.
    public function resolve(string $source, string $id): array
    {
        $s = $this->desk->resolve($source, $id);
        $rule = $s['rule'];
        $current = $s['available'] && !$s['stale'];
        $public = $current && !$s['staffOnly'] && (bool) $rule?->is_public;
        $student_ids = $s['available'] && $s['studentsAllowed']
            ? $this->desk->roster($s)->pluck('id')->map(fn ($value) => (int) $value)->all() : [];
        $pamong_ids = $officers = [];
        $mode = $rule?->pamong_mode ?? 'auto';
        if ($current && $s['pamongAllowed'] && in_array($mode, ['auto','selected'], true)) {
            $query = $this->accounts(true);
            if ($mode === 'selected') {
                $query->whereKey(json_decode($rule->pamong_ids ?? '[]', true, flags: JSON_THROW_ON_ERROR));
            }
            if (($source === 'kbm' && $mode === 'auto') || ($source === 'activity' && $s['grades'] !== null)) {
                $query->whereHas('siswa', fn ($q) => $q->active()->whereIn('school_grade', $s['grades']));
            }
            $pamong_ids = $query->pluck('id')->map(fn ($value) => (int) $value)->all();
        }
        $grants = json_decode($rule?->officers ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        if ($current && $grants) {
            foreach ($this->accounts()->whereKey(array_keys($grants))->get() as $user) {
                if (!$user->isLocked() && !$user->must_change_password) {
                    $officers[(int) $user->id] = array_values(array_intersect(array_keys(self::FLAGS), $grants[$user->id]));
                }
            }
        }
        return $s + compact('public', 'student_ids', 'pamong_ids', 'officers');
    }

    public function candidates(string $from, string $to): iterable
    {
        $sources = [
            'kbm'=>TeacherScheduleSession::inSessionDays($from, $to)->where('status', 'scheduled')
                ->whereHas('period', fn ($q) => $q->where('status', 'published'))->orderBy('session_date')->pluck('id'),
            'activity'=>DB::table('kbm_activities')->whereNull('cancelled_at')->whereBetween('date', [$from,$to])
                ->whereIn('type', ['pkg_monthly','extra_activity'])->orderBy('date')->pluck('id'),
        ];
        foreach ($sources as $source => $ids) {
            foreach ($ids as $id) {
                try {
                    $event = $this->resolve($source, (string) $id);
                } catch (NotFoundHttpException|ModelNotFoundException) {
                    // Non-attendance audience, unsupported legacy slot, or removed since selection.
                    continue;
                }
                if ($event['available'] && $event['date'] >= $from && $event['date'] <= $to) {
                    yield $event;
                }
            }
        }
    }

    public static function fields(): array
    {
        return [
            'enabled'=>'required|boolean', 'public'=>'sometimes|boolean', 'early'=>'required|integer|between:0,180',
            'late'=>'required|integer|between:0,240', 'after_end'=>'required|integer|between:0,180',
            'methods'=>'required|array|list|min:1|max:3', 'methods.*'=>'required|string|distinct|in:manual,face,qr',
            'pamong_mode'=>'sometimes|required|in:none,auto,selected', 'pamong_ids'=>'required_if:pamong_mode,selected|array|list|max:500',
            'pamong_ids.*'=>'integer|min:1|distinct', 'officers'=>'sometimes|array|max:100',
            'officers.*'=>'array|list|min:1|max:6', 'officers.*.*'=>'string|in:'.implode(',', array_keys(self::FLAGS)),
        ];
    }

    public function validateTargets(array $data): array
    {
        abort_if(isset($data['pamong_ids']) && !isset($data['pamong_mode']), 422, 'Pilih mode Pamong.');
        if (isset($data['pamong_mode'])) {
            $ids = $data['pamong_mode'] === 'selected' ? array_map('intval', $data['pamong_ids']) : [];
            abort_if($ids && $this->accounts(true)->whereKey($ids)->count() !== count($ids), 422, 'Pilihan Pamong tidak aktif.');
            $data['pamong_ids'] = $ids;
        }
        if (isset($data['public'])) {
            $data['officers'] ??= [];
        }
        if ($grants = $data['officers'] ?? []) {
            $ids = array_keys($grants);
            foreach ($ids as $id) {
                abort_unless(is_int($id) && $id > 0, 422, 'Petugas tidak valid.');
            }
            abort_if($this->accounts()->whereKey($ids)->count() !== count($ids), 422, 'Petugas tidak aktif.');
        }
        return $data;
    }
}
