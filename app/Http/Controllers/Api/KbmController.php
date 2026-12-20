<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MateriRppJournal;
use App\Models\Siswa;
use App\Models\TeacherScheduleSession;
use App\Models\User;
use App\Services\KbmPlanner;
use App\Services\KbmTargets;
use App\Services\MateriRppJournalWorkflowService;
use App\Services\MobileAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

final class KbmController extends Controller
{
    private function role(Request $request): string
    {
        $actor = $request->user();
        $token = $actor->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken && $token->getKey(), 403);
        if ($actor instanceof Siswa) {
            abort_unless($actor->isActive() && MobileAccount::roleOf($actor, $token) === 'siswa', 403);
            return 'siswa';
        }
        abort_unless($actor instanceof User && $actor->isActive() && ! $actor->isLocked() && ! $actor->must_change_password, 403);
        if ($actor->isGuru()) {
            abort_unless($token->can('kbm:guru') && $actor->teacherProfile?->is_active, 403);
            return 'guru';
        }
        abort_unless($token->can('*'), 403);
        if ($actor->isAdmin()) {
            return 'admin';
        }
        abort_unless($actor->isTeacher() && app(MateriRppJournalWorkflowService::class)->canUseStaffJournal($actor), 403);
        return 'teacher';
    }

    public function catalog(Request $request, KbmTargets $targets): array
    {
        abort_unless($this->role($request) === 'admin', 403);
        return ['data' => array_values($targets->catalog())];
    }

    public function generate(Request $request, KbmPlanner $planner): array
    {
        abort_unless($this->role($request) === 'admin', 403);
        $settings = $request->validate([
            'semester' => 'required|integer|in:1,2',
            'start_time' => ['required', 'date_format:H:i', 'regex:/^(1[89]|2[01]):[0-5]\d$|^22:[0-2]\d$/D'],
            'excluded_dates' => 'sometimes|array|list|max:184',
            'excluded_dates.*' => 'date_format:Y-m-d|distinct',
            'materials' => 'sometimes|array:'.implode(',', KbmTargets::GRADES),
            'materials.*' => 'array|list|max:100',
            'materials.*.*' => ['string', 'regex:/^[a-f0-9]{64}$/D'],
        ]);
        foreach ($settings['materials'] ?? [] as $items) {
            if (count(array_unique($items)) !== count($items)) {
                throw ValidationException::withMessages(['materials' => 'Materi ganda.']);
            }
        }
        $settings['semester'] = (int) $settings['semester'];
        $snapshot = $planner->build($settings);
        $id = (string) Str::uuid();
        DB::table('kbm_plans')->insert([
            'id' => $id, 'settings' => json_encode($settings, JSON_THROW_ON_ERROR),
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return $this->preview($request, $id);
    }

    public function preview(Request $request, string $id): array
    {
        abort_unless($this->role($request) === 'admin', 403);
        $plan = DB::table('kbm_plans')->where('id', $id)->first();
        abort_unless($plan, 404);
        $snapshot = json_decode($plan->snapshot, true, flags: JSON_THROW_ON_ERROR);
        foreach ($snapshot['sessions'] as &$row) {
            unset($row['profile'], $row['existing']);
        }
        return ['data' => json_decode($plan->settings, true) + $snapshot + [
            'id' => $id, 'excluded_dates' => [], 'status' => $plan->published_at ? 'published' : 'draft',
            'publishable' => ! $plan->published_at && ! $snapshot['gaps'],
        ]];
    }

    public function publish(Request $request, string $id, KbmPlanner $planner): array
    {
        abort_unless($this->role($request) === 'admin', 403);
        $request->validate(['confirm' => 'required|accepted']);
        try {
            DB::transaction(function () use ($request, $id, $planner) {
                $plan = DB::table('kbm_plans')->where('id', $id)->lockForUpdate()->first();
                abort_unless($plan, 404);
                abort_if($plan->published_at, 409, 'Sudah terbit.');
                $planner->publish($plan, $request->user()->id);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Jadwal bentrok.');
        }
        return ['data' => ['id' => $id, 'status' => 'published']];
    }

    private function visible(Request $request, string $role, ?string $id, ?string $month = null)
    {
        $actor = $request->user();
        $query = TeacherScheduleSession::query()->leftJoin('kbm_lessons as lesson', 'lesson.session_id', '=', 'teacher_schedule_sessions.id')
            ->whereBetween('session_date', ['2027-01-01', '2027-12-31'])->whereIn('rombel', ['smp', 'sma'])
            ->where(fn ($q) => $q->whereNotNull('lesson.id')->orWhereHas('assignments', fn ($a) => $a
                ->where('role', 'main')->where('confirmation_status', '!=', 'declined')))
            ->select('teacher_schedule_sessions.*', 'lesson.id as uuid', 'lesson.targets')
            ->where('status', 'scheduled')->whereHas('period', fn ($q) => $q->where('status', 'published'))
            ->with('assignments.teacher')->orderBy('session_date')->orderBy('rombel');
        if ($request->isMethod('put')) {
            $query->where('lesson.id', $id);
        }
        if ($month) {
            $query->whereMonth('session_date', substr($month, 5));
        }
        $grades = KbmTargets::GRADES;
        if ($role === 'guru') {
            $query->whereHas('assignments', fn ($q) => $q->where('teacher_profile_id', $actor->teacherProfile->id)
                ->where('confirmation_status', '!=', 'declined'));
        } elseif ($role !== 'admin') {
            $grades = array_values(array_filter($role === 'siswa' ? [$actor->school_grade] :
                Siswa::active()->assignedTo($actor->id)->distinct()->pluck('school_grade')->all(),
                fn ($g) => in_array($g, KbmTargets::GRADES, true)));
            $query->whereIn('rombel', array_unique(array_map(fn ($g) => substr($g, 0, 3), $grades)));
        }
        if ($request->isMethod('put')) {
            $query->lockForUpdate();
        }
        $rows = $query->get()->each(function ($row) {
            if (! $row->uuid) {
                $row->uuid = KbmPlanner::lessonId($row->id);
            }
        });
        // Resolve provisional IDs only inside the same authorized schedule scope.
        if ($id) {
            $rows = $rows->whereStrict('uuid', $id);
        }
        abort_if($id && ! $rows->count(), 404);
        return [$rows, $grades];
    }

    private function owner(Request $request): array
    {
        return ['owner_type' => $request->user() instanceof Siswa ? 'siswa' : 'user', 'owner_id' => $request->user()->id];
    }

    private function available(TeacherScheduleSession $row): bool
    {
        return $row->targets !== null && now('Asia/Jakarta')->format('Y-m-d H:i:s') >= $row->session_date->toDateString().' '.KbmPlanner::clock($row->end_time);
    }

    public function sessions(Request $request, ?string $id = null): array
    {
        $role = $this->role($request);
        $input = $request->validate(['month' => ['sometimes', 'date_format:Y-m', 'starts_with:2027-']]);
        [$rows, $grades] = $this->visible($request, $role, $id, $id ? null : ($input['month'] ?? null));
        $entries = DB::table('kbm_journals')->where($this->owner($request))->where('role', $role)
            ->whereIn('lesson_id', $rows->pluck('uuid'))->pluck('entry', 'lesson_id');
        $data = $rows->map(function ($row) use ($grades, $entries) {
            $main = $row->mainAssignment();
            return [
                'id' => $row->uuid, 'date' => $row->session_date->toDateString(), 'semester' => $row->session_date->month > 6 ? 1 : 2,
                'rombel' => $row->rombel, 'start_time' => substr($row->start_time, 0, 5), 'end_time' => substr($row->end_time, 0, 5),
                'teacher' => $main?->confirmation_status === 'declined' ? null : $main?->teacher?->publicDisplayName(),
                'targets' => array_values(array_filter(json_decode($row->targets ?? '[]', true), fn ($t) => in_array($t['grade'], $grades, true))),
                'can_submit' => $this->available($row),
                'journal' => isset($entries[$row->uuid]) ? json_decode(Crypt::decryptString($entries[$row->uuid]), true) : null,
            ];
        });
        return ['role' => $role, 'data' => $id ? $data->first() : $data];
    }

    public function journal(Request $request, string $id): array
    {
        $role = $this->role($request);
        return DB::transaction(function () use ($request, $id, $role) {
            [$rows] = $this->visible($request, $role, $id);
            abort_unless($this->available($rows->first()), 409, 'Sesi belum selesai.');
            $text = 'required|string|max:2000';
            $rules = match ($role) {
                'siswa' => ['reflection' => $text],
                'teacher' => ['observation' => $text],
                'admin' => ['evaluation' => $text],
                'guru' => [
                    'realization_status' => ['required', Rule::in([MateriRppJournal::STATUS_TERLAKSANA,
                        MateriRppJournal::STATUS_SEBAGIAN, MateriRppJournal::STATUS_TIDAK_TERLAKSANA])],
                    'notes' => $text, 'obstacles' => 'nullable|string|max:2000', 'follow_up' => 'nullable|string|max:2000',
                ],
            };
            if (array_diff(array_keys($request->all()), array_keys($rules))) {
                throw ValidationException::withMessages(['journal' => 'Kolom tidak diizinkan.']);
            }
            $entry = $request->validate($rules);
            DB::table('kbm_journals')->upsert([$this->owner($request) + [
                'lesson_id' => $rows->first()->uuid, 'role' => $role,
                'entry' => Crypt::encryptString(json_encode($entry, JSON_THROW_ON_ERROR)),
                'created_at' => now(), 'updated_at' => now(),
            ]], ['lesson_id', 'owner_type', 'owner_id'], ['entry', 'updated_at', 'role']);
            return ['data' => $entry];
        });
    }
}
