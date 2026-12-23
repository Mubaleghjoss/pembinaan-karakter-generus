<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MateriRppJournal;
use App\Models\Siswa;
use App\Models\TeacherScheduleSession;
use App\Models\User;
use App\Services\KbmGroups;
use App\Services\KbmDuty;
use App\Services\KbmAttendance;
use App\Services\KbmEvidence;
use App\Services\KbmPlanner;
use App\Services\KbmRoom;
use App\Services\KbmTargets;
use App\Services\KbmAcademic;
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

class KbmController extends Controller
{
    protected function actor(Request $request): User|Siswa
    {
        $actor = $request->user();
        abort_unless($actor instanceof User || $actor instanceof Siswa, 403);
        return $actor;
    }

    protected function role(Request $request): string
    {
        $actor = $this->actor($request);
        $token = $actor->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken && $token->getKey(), 403);
        if ($actor instanceof Siswa) {
            abort_unless($actor->isActive() && MobileAccount::roleOf($actor, $token) === 'siswa', 403);
            return 'siswa';
        }
        abort_unless($token->can($actor->isGuru() ? 'kbm:guru' : '*'), 403);
        return $this->staffRole($actor);
    }

    final protected function staffRole(User $actor): string
    {
        abort_unless($actor->isActive() && ! $actor->isLocked() && ! $actor->must_change_password, 403);
        if ($actor->isGuru()) {
            abort_unless($actor->teacherProfile?->is_active, 403);
            return 'guru';
        }
        if ($actor->isAdmin()) {
            return 'admin';
        }
        abort_unless($actor->isTeacher() && app(MateriRppJournalWorkflowService::class)->canUseStaffJournal($actor), 403);
        return 'teacher';
    }

    public function catalog(Request $request, KbmTargets $targets): array
    {
        abort_unless($this->role($request) === 'admin', 403);
        return ['data' => array_values(array_map(fn ($item) => ['title'=>\App\Services\KbmEvidence::display($item['title'])] + $item, $targets->catalog()))];
    }

    protected function ownPlans(Request $request): \Illuminate\Database\Query\Builder
    {
        abort_unless($this->role($request) === 'admin', 403);
        return DB::table('kbm_plans')->where('created_by', $this->actor($request)->id)
            ->whereNull('settings->period->from');
    }

    public function drafts(Request $request): \Illuminate\Http\JsonResponse
    {
        $plans = $this->ownPlans($request);
        $page = (int) ($request->validate(['page' => 'sometimes|integer|min:1|max:1000000'])['page'] ?? 1);
        $results = $plans->whereNull('published_at')->orderByDesc('created_at')->orderByDesc('id')
            ->simplePaginate(10, ['id', 'created_at', 'settings->semester as semester',
                'settings->start_time as start_time'], 'page', $page);

        return response()->json(['role' => 'admin', 'data' => [
            'page' => $page, 'more' => $results->hasMorePages(),
            'records' => $results->getCollection()->map(fn ($plan) => [
                'id' => $plan->id, 'semester' => (int) $plan->semester,
                'start_time' => $plan->start_time, 'created_at' => $plan->created_at,
            ]),
        ]])->header('Cache-Control', 'private, no-store');
    }

    private function editableSlot(array $row, array $settings, $months, string $now): bool
    {
        return empty($row['existing']) && !$months->has(substr($row['date'], 0, 7))
            && $row['date'].' '.$settings['start_time'] > $now;
    }

    private function fixedMonths(): \Illuminate\Support\Collection
    {
        return \App\Models\TeacherSchedulePeriod::whereYear('month', 2027)->get(['month'])
            ->mapWithKeys(fn ($p) => [$p->month->format('Y-m') => true]);
    }

    public function generate(Request $request, KbmPlanner $planner): array
    {
        abort_unless($this->role($request) === 'admin', 403);
        $source = $request->validate(['from_draft' => 'sometimes|required|uuid'])['from_draft'] ?? null;
        $cleared = [];
        if ($source) {
            $parent = $this->ownPlans($request)->where('id', $source)->first();
            abort_unless($parent, 404);
            abort_if($parent->published_at, 409, 'Sudah terbit.');
            $base = json_decode($parent->settings, true, flags: JSON_THROW_ON_ERROR);
            $allowed = $request->has('clear_teacher') ? ['from_draft', 'clear_teacher']
                : ['from_draft', 'pin', 'move', 'room', 'reference'];
            if (array_diff(array_keys($request->all()), $allowed)) {
                throw ValidationException::withMessages(['from_draft' => 'Gunakan perubahan draf saja.']);
            }
            $patch = $request->validate([
                'clear_teacher' => 'sometimes|required|array:slot',
                'clear_teacher.slot' => 'required_with:clear_teacher|string|max:60',
                'pin' => 'sometimes|required|array:slot,teacher',
                'pin.slot' => 'required_with:pin|string|max:60', 'pin.teacher' => 'present_with:pin|nullable|string|regex:/^[a-f0-9]{64}$/D',
                'move' => 'sometimes|required|array:piece,date', 'move.piece' => 'required_with:move|string|regex:/^[a-f0-9]{64}$/D',
                'move.date' => 'present_with:move|nullable|date_format:Y-m-d']);
            $extra = $request->validate([
                'room'=>'sometimes|required|array:slot,name','room.slot'=>'required_with:room|string|max:60',
                'room.name'=>'present_with:room|nullable|string|max:60',
                'reference'=>'sometimes|required|array:target,value','reference.target'=>'required_with:reference|string|regex:/^[a-f0-9]{64}$/D',
                'reference.value'=>'present_with:reference|nullable|array:type,source,context,from,to',
            ]);
            foreach (['room'=>['room_locks','slot','name'], 'reference'=>['references','target','value']] as $kind=>[$bucket,$field,$value]) {
                if (isset($extra[$kind])) {
                    $key = $extra[$kind][$field];
                    if ($extra[$kind][$value] === null) {
                        unset($base[$bucket][$key]);
                    } else {
                        $base[$bucket][$key] = $extra[$kind][$value];
                    }
                }
            }
            // Only derive vacancies from the saved draft, never from client settings.
            $cleared = $base['cleared_teachers'] ?? [];
            $kind = isset($patch['clear_teacher']) ? 'clear_teacher' : 'pin';
            if (isset($patch[$kind])) {
                $slot = $patch[$kind]['slot'];
                $saved = json_decode($parent->snapshot, true, flags: JSON_THROW_ON_ERROR);
                $row = collect($saved['sessions'])->first(fn ($s) => $s['date'].'@'.$s['start_time'].'@'.$s['rombel'] === $slot);
                if (!$row || !$this->editableSlot($row, $base, $this->fixedMonths(), now('Asia/Jakarta')->format('Y-m-d H:i'))
                    || ($kind === 'clear_teacher' && empty($row['profile']))) {
                    throw ValidationException::withMessages([$kind.'.slot' => 'Penugasan guru tidak dapat diubah.']);
                }
                if ($kind === 'clear_teacher') {
                    unset($base['pins'][$slot]);
                    $cleared[$slot] = true;
                } else {
                    unset($cleared[$slot]);
                }
            }
            foreach (['pin' => ['slot','teacher'], 'move' => ['piece','date']] as $kind => [$key,$field]) {
                if (isset($patch[$kind])) {
                    $id = $patch[$kind][$key];
                    if ($patch[$kind][$field] === null) {
                        unset($base[$kind.'s'][$id]);
                    } else {
                        $base[$kind.'s'][$id] = $patch[$kind][$field];
                    }
                }
            }
            $request->merge($base + ['from_draft' => $source]);
        } elseif ($request->hasAny(['clear_teacher','cleared_teachers','pin','move','pins','moves','room','room_locks','reference','references'])) {
            throw ValidationException::withMessages(['from_draft' => 'Pilih draf terlebih dahulu.']);
        }
        $settings = $request->validate([
            'capacity'=>'nullable|integer|between:1,1000',
            'rooms'=>'sometimes|array|list|max:60','rooms.*'=>'array:name,capacity',
            'rooms.*.name'=>'required|string|max:60','rooms.*.capacity'=>'required|integer|between:1,1000',
            'room_locks'=>'sometimes|array|max:1500','room_locks.*'=>'required|string|max:60',
            'references'=>'sometimes|array|max:600','references.*'=>'array:type,source,context,from,to',
            'references.*.type'=>'required|string|in:ayat,hadits,bab',
            'references.*.source'=>'required|string|max:160','references.*.context'=>'required|string|max:100',
            'references.*.from'=>'required|integer|between:1,999999','references.*.to'=>'required|integer|between:1,999999',
            'groups' => 'sometimes|array|max:400', 'groups.*' => 'required|string|max:32',
            'pins' => 'sometimes|array|max:1500', 'pins.*' => 'required|string|regex:/^[a-f0-9]{64}$/D',
            'moves' => 'sometimes|array|max:1500', 'moves.*' => 'required|date_format:Y-m-d',
            'semester' => 'required|integer|in:1,2',
            'minutes' => 'sometimes|array:quran,hadits,other|size:3',
            'minutes.*' => 'required|integer|between:1,88',
            'overrides' => 'sometimes|array|list|max:184',
            'overrides.*' => 'array:date,minutes',
            'overrides.*.date' => 'required|date_format:Y-m-d',
            'overrides.*.minutes' => 'required|array:quran,hadits,other|size:3',
            'overrides.*.minutes.*' => 'required|integer|between:1,88',
            'material_pos' => 'sometimes|array|max:600',
            'material_pos.*' => 'required|string|in:quran,hadits,other',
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
        foreach ($settings['rooms'] ?? [] as $i=>$room) {
            $settings['rooms'][$i]['name'] = trim(preg_replace('/\s+/u',' ', $room['name']));
        }
        $settings['semester'] = (int) $settings['semester'];
        $settings['minutes'] ??= KbmTargets::DEFAULTS;
        if ($cleared) {
            $settings['cleared_teachers'] = $cleared;
        }
        $snapshot = $planner->build($settings);
        $id = (string) Str::uuid();
        DB::table('kbm_plans')->insert([
            'id' => $id, 'settings' => json_encode($settings, JSON_THROW_ON_ERROR),
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_by' => $this->actor($request)->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return $this->preview($request, $id);
    }

    public function preview(Request $request, string $id): array
    {
        $plan = $this->ownPlans($request)->where('id', $id)->first();
        abort_unless($plan, 404);
        $snapshot = json_decode($plan->snapshot, true, flags: JSON_THROW_ON_ERROR);
        $settings = json_decode($plan->settings, true, flags: JSON_THROW_ON_ERROR);
        unset($settings['published_rooms'], $settings['cleared_teachers']);
        $months = $this->fixedMonths();
        $now = now('Asia/Jakarta')->format('Y-m-d H:i');
        foreach ($snapshot['sessions'] as &$row) {
            $row['slot'] = $row['date'].'@'.$row['start_time'].'@'.$row['rombel'];
            $row['editable'] = !$plan->published_at && $this->editableSlot($row, $settings, $months, $now);
            $row['teacher_key'] = isset($row['profile']) ? KbmGroups::teacherKey($row['profile']) : null;
            $row['grades'] = KbmGroups::grades($row['rombel']);
            foreach ($row['targets'] as &$unit) {
                if (isset($unit['key'], $unit['portion'])) {
                    $original = $unit;
                    unset($original['locked_from'], $original['reference']);
                    $unit['piece'] = KbmGroups::piece($unit['locked_from'] ?? $row['date'], $original);
                }
                $unit = KbmAcademic::present($unit);
            }
            unset($unit, $row['profile'], $row['existing']);
            if (isset($row['minutes'])) {
                $row['positions'] = KbmTargets::positions($row['minutes'], $row['targets'],
                    $row['grades']);
            }
        }
        unset($row);
        return ['data' => $settings + $snapshot + [
            'coverage' => \App\Services\KbmCoverage::summarize($snapshot['sessions'], $snapshot['gaps']),
            'teachers' => $plan->published_at ? [] : \App\Models\TeacherProfile::eligible()->orderBy('id')->get()
                ->filter(fn ($t) => $t->canServeRole('main'))->map(fn ($t) => ['key' => KbmGroups::teacherKey($t->id),
                    'name' => $t->publicDisplayName(), 'levels' => $t->rombels, 'nights' => $t->available_nights,
                    'limit' => $t->monthly_limit])->values(),
            'id' => $id, 'excluded_dates' => [], 'status' => $plan->published_at ? 'published' : 'draft',
            'supports_clear_teacher' => true,
            'publishable' => ! $plan->published_at && ! $snapshot['gaps'],
        ]];
    }

    public function publish(Request $request, string $id, KbmPlanner $planner): array
    {
        abort_unless($this->role($request) === 'admin', 403);
        $request->validate(['confirm' => 'required|accepted']);
        try {
            DB::transaction(function () use ($request, $id, $planner) {
                $plan = $this->ownPlans($request)->where('id', $id)->lockForUpdate()->first();
                abort_unless($plan, 404);
                abort_if($plan->published_at, 409, 'Sudah terbit.');
                $planner->publish($plan, $this->actor($request)->id);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Jadwal bentrok.');
        }
        return ['data' => ['id' => $id, 'status' => 'published']];
    }

    protected function reportRole(Request $request): string
    {
        $actor = $this->actor($request);
        if ($actor instanceof Siswa && $actor->isActive() && MobileAccount::from($request)->role === 'ortu') {
            return 'ortu';
        }
        return $this->role($request);
    }

    public function reports(Request $request, \App\Services\KbmReport $service)
    {
        $role = $this->reportRole($request);
        $input = $request->validate([
            'period' => 'required|string|in:day,week,month,semester,year',
            'date' => 'required|date_format:Y-m-d|starts_with:2027-',
            'grade' => 'nullable|string|in:'.implode(',', KbmTargets::GRADES),
            'student' => 'nullable|string|regex:/^[a-f0-9]{64}$/D',
            'format' => 'sometimes|string|in:pdf,xlsx,rapor',
            'version' => 'required_if:format,rapor|uuid',
        ]);
        $scope = $role === 'ortu' ? 'siswa' : $role;
        [$rows, $grades] = $this->visible($request, $scope, null);
        $data = $service->build($request, $input, $rows, $grades, $scope, $this->actor($request));
        if ($input['period'] === 'semester' && count($data['students']) === 1 && in_array($role,['admin','ortu','siswa'],true)) {
            $id = app(KbmRoom::class)->roster($request,$scope,$grades,$this->actor($request)->id)->get($data['students'][0]['student'])?->id;
            abort_unless($id,404);
            $data['rapor'] = KbmEvidence::displayCard(app(KbmEvidence::class)->card($data,$id,$role === 'admin'));
            // KBM teaching assignments alone confer no tracer or ledger access.
            $actor = $this->actor($request);
            if (isset($input['student']) && !isset($input['format']) && ($role === 'admin'
                || ($actor instanceof Siswa && $actor->canLogin() && $actor->id === $id))) {
                $data['verified_context'] = app(\App\Services\KbmVerifiedContext::class)
                    ->summary($id, $data['from'], $data['as_of']);
            }
        }
        if (isset($input['student']) && !isset($input['format'])) {
            $data['coaching'] = app(\App\Services\KbmCoaching::class)->steps($data, $role);
        }
        if (($input['format'] ?? null) === 'rapor') {
            $card = $data['rapor'] ?? null;
            abort_unless($card && $card['status'] === 'verified',404);
            if ($card['id'] !== $input['version']) {
                abort_unless($role === 'admin',404);
                $entry = collect($card['history'])->whereStrict('id',$input['version'])->firstWhere('status','verified');
                abort_unless($entry,404);
                $snapshot = $entry['version'] === 1 ? DB::table('kbm_rapor')->where('id',$entry['id'])
                    : DB::table('kbm_rapor_versions')->where('uuid',$entry['id']);
                $card = $entry + ['summary'=>Crypt::decrypt($snapshot->whereNotNull('verified_at')->value('snapshot'))];
            }
            return app(\App\Services\KbmReportExport::class)->verified($card);
        }
        if (isset($input['format'])) {
            return app(\App\Services\KbmReportExport::class)->download($data, $input['format']);
        }
        return response()->json(compact('role', 'data'))->header('Cache-Control', 'private, no-store');
    }

    public function rapor(Request $request)
    {
        abort_unless($this->role($request) === 'admin',403);
        $input = $request->validate(['date'=>'required|date_format:Y-m-d|starts_with:2027-',
            'student'=>'required|string|size:64','action'=>'required|string|in:draft,verify,correct',
            'id'=>'required_if:action,verify,correct|uuid','reason'=>'required_if:action,correct|string|max:500']);
        $student = app(KbmRoom::class)->roster($request,'admin',KbmTargets::GRADES,$this->actor($request)->id)->get($input['student']);
        abort_unless($student,404);
        return DB::transaction(function () use ($request,$input,$student) {
            Siswa::active()->whereKey($student->id)->lockForUpdate()->firstOrFail();
            [$rows,$grades] = $this->visible($request,'admin',null);
            $report = app(\App\Services\KbmReport::class)->build($request,$input+['period'=>'semester'],$rows,$grades,'admin',$this->actor($request));
            $card = app(KbmEvidence::class)->card($report,$student->id,true,$input+['actor'=>$this->actor($request)->id]);
            return response()->json(['data'=>KbmEvidence::displayCard($card)])->header('Cache-Control','private, no-store');
        },3);
    }

    public function reminders(Request $request)
    {
        $role = $this->reportRole($request);
        $scope = $role === 'ortu' ? 'siswa' : $role;
        [$rows,$grades] = $this->visible($request,$scope,null);
        $input = $request->validate([
            'student'=>'nullable|string|regex:/^[a-f0-9]{64}$/D',
            'window'=>'sometimes|in:due,late,today,upcoming,all',
            'state'=>'sometimes|in:all,pending,contacted',
        ]);
        $data = app(\App\Services\KbmReport::class)->build($request,
            $input + ['period'=>'year','date'=>'2027-01-01','reminders'=>true], $rows,$grades,$scope,$this->actor($request));
        return response()->json(compact('role','data'))->header('Cache-Control','private, no-store');
    }

    public function contact(Request $request, string $id)
    {
        abort_unless($this->role($request) === 'teacher',403);
        $actor = $this->actor($request);
        $input = $request->validate(['student'=>'required|string|size:64','target'=>'required|string|size:64',
            'assessment'=>'required|string|size:64','task'=>'required|uuid']);
        DB::transaction(function () use ($request,$id,$input,$actor) {
            [$rows,$grades] = $this->visible($request,'teacher',$id);
            $row = $rows->first();
            $learner = app(KbmRoom::class)->roster($request,'teacher',array_intersect($grades,KbmGroups::grades($row->rombel)), $actor->id)->get($input['student']);
            abort_unless($learner && $row->minutes && collect(json_decode($row->targets,true))->contains(fn ($t) =>
                $t['grade'] === $learner->school_grade && ($t['key'] ?? null) === $input['target']),404);
            abort_unless(DB::table('pamong_siswa')->where('pamong_id',$actor->id)->where('siswa_id',$learner->id)
                ->whereNull('ended_at')->lockForUpdate()->first(),404);
            $score = DB::table('kbm_assessments')->where(['lesson_id'=>$id,'siswa_id'=>$learner->id,'target'=>$input['target']])
                ->latest('id')->lockForUpdate()->first();
            abort_unless($score?->rating && KbmEvidence::key($score->id) === $input['assessment'],409,'Penilaian berubah.');
            $task = DB::table('kbm_followups')->where('assessment_id',$score->id)->where('id',$input['task'])->lockForUpdate()->first();
            abort_unless($task,404);
            abort_if($task->completed_at || $task->due > now('Asia/Jakarta')->toDateString() || DB::table('kbm_followup_contacts')
                ->where('task_id',$task->id)->exists(),409,'Tugas belum jatuh tempo atau sudah ditangani.');
            DB::table('kbm_followup_contacts')->insert(['task_id'=>$task->id,'pamong_id'=>$actor->id,'contacted_at'=>now()]);
        },3);
        return response()->json(['data'=>['contacted'=>true]])->header('Cache-Control','private, no-store');
    }

    public function attendance(Request $request)
    {
        $role = $this->role($request);
        abort_unless(in_array($role, ['guru', 'admin'], true), 403);
        $actor = $this->actor($request);
        $page = $request->validate(['page'=>'sometimes|integer|min:1|max:100000'])['page'] ?? 1;
        $data = app(KbmAttendance::class)->listing($role === 'guru' ? $actor->teacherProfile->id : null, $actor->id, $page);
        return response()->json(compact('data'))->header('Cache-Control', 'private, no-store');
    }

    public function attendanceSubmit(Request $request, string $id)
    {
        abort_unless($this->role($request) === 'guru', 403);
        $rules = ['action'=>'required|string|in:out,correct', 'version'=>'required|string|size:64'];
        if ($request->input('action') === 'correct') {
            $rules += ['in'=>'required|string|date_format:Y-m-d H:i:s', 'out'=>'required|string|date_format:Y-m-d H:i:s', 'reason'=>'required|string|max:500'];
        }
        $data = app(KbmAttendance::class)->submit($this->actor($request), $id, $this->attendanceFields($request, $rules));
        return response()->json(compact('data'))->header('Cache-Control', 'private, no-store');
    }

    public function attendanceReview(Request $request, string $id)
    {
        abort_unless($this->role($request) === 'admin', 403);
        $input = $this->attendanceFields($request, ['action'=>'required|string|in:approve,reject', 'note'=>'required|string|max:500']);
        $data = app(KbmAttendance::class)->review($this->actor($request)->id, $id, $input);
        return response()->json(compact('data'))->header('Cache-Control', 'private, no-store');
    }

    private function attendanceFields(Request $request, array $rules): array
    {
        if (array_diff(array_keys($request->all()), array_keys($rules))) {
            throw ValidationException::withMessages(['action'=>'Kolom tidak diizinkan.']);
        }
        return $request->validate($rules);
    }

    public function duty(Request $request, string $id)
    {
        $role = $this->role($request);
        abort_unless(in_array($role,['admin','guru'],true),403);
        $actor = $this->actor($request);
        $profile = $role === 'guru' ? $actor->teacherProfile->id : null;
        $service = app(KbmDuty::class);
        $data = DB::transaction(function () use ($request,$role,$id,$actor,$profile,$service) {
            if ($profile && $request->isMethod('put')) {
                \App\Models\TeacherProfile::whereKey($profile)->where('user_id',$actor->id)->where('is_active',true)->lockForUpdate()->firstOrFail();
            }
            $row = $this->visible($request,$role,$id)[0]->first();
            abort_unless($row->minutes,404);
            if (!$request->isMethod('put')) {
                return $service->detail($row,$profile,$actor->id);
            }
            $rules = $profile ? ['action'=>'required|string|in:in,out'] : [
                'action'=>'required|string|in:cover,swap','main'=>'required|string|size:64','teacher'=>'required|string|size:64',
                'swap_with'=>'required_if:action,swap|prohibited_unless:action,swap|uuid','reason'=>'required|string|max:500'];
            if (array_diff(array_keys($request->all()),array_keys($rules))) {
                throw ValidationException::withMessages(['action'=>'Kolom tidak diizinkan.']);
            }
            $input = $request->validate($rules);
            if ($profile) {
                return $service->punch($row,$profile,$actor->id,$input['action']);
            }
            $rows = [$row];
            if ($input['action'] === 'swap') {
                $other = $this->visible($request,'admin',$input['swap_with'])[0]->first();
                abort_unless($other->minutes,404);
                $rows[] = $other;
            }
            $service->change($rows,$input,$actor->id);
            return ['action'=>$input['action']];
        },3);
        return response()->json(compact('data'))->header('Cache-Control','private, no-store');
    }

    private function visible(Request $request, string $role, ?string $id, ?string $month = null)
    {
        $actor = $this->actor($request);
        $query = TeacherScheduleSession::query()->leftJoin('kbm_lessons as lesson', 'lesson.session_id', '=', 'teacher_schedule_sessions.id')
            ->where(fn ($q) => $q->whereIn('rombel', ['smp', 'sma'])->orWhereNotNull('lesson.id'))
            ->where(fn ($q) => $q->whereNotNull('lesson.id')->orWhereHas('assignments', fn ($a) => $a
                ->where('role', 'main')->where('confirmation_status', '!=', 'declined')))
            ->select('teacher_schedule_sessions.*', 'lesson.id as uuid', 'lesson.targets', 'lesson.minutes', 'lesson.plan_id')
            ->where('status', 'scheduled')->whereHas('period', fn ($q) => $q->where('status', 'published'))
            ->with('assignments.teacher')->orderBy('session_date')->orderBy('start_time')->orderBy('rombel');
        if ($request->isMethod('put')) {
            $query->where('lesson.id', $id);
        }
        if ($month) {
            $query->whereYear('session_date', substr($month, 0, 4))->whereMonth('session_date', substr($month, 5));
        }
        $grades = KbmTargets::GRADES;
        if ($role === 'guru') {
            $query->whereHas('assignments', fn ($q) => $q->where('teacher_profile_id', $actor->teacherProfile->id)
                ->where('confirmation_status', '!=', 'declined'));
        } elseif (! in_array($role, ['admin', 'shared'], true)) {
            $grades = array_values(array_filter($role === 'siswa' ? [$actor->school_grade] :
                Siswa::active()->assignedTo($actor->id)->distinct()->pluck('school_grade')->all(),
                fn ($g) => in_array($g, KbmTargets::GRADES, true)));
            // Linked groups may span both levels. Filter by exact grade before resolving IDs.
        }
        if ($request->isMethod('put')) {
            $query->lockForUpdate()->with(['assignments'=>fn ($q) => $q->lockForUpdate()]);
        }
        $rows = $query->get()->filter(fn ($row) => array_intersect($grades, KbmGroups::grades($row->rombel)))
            ->values()->each(function ($row) {
            if (! $row->uuid) {
                $row->uuid = KbmPlanner::lessonId($row->id);
            }
        });
        if ($role === 'guru' && $request->isMethod('put')) {
            // Recheck the locked assignment, not just the pre-lock existence subquery.
            $rows = $rows->filter(fn ($r) => $r->assignments->contains(fn ($a) =>
                $a->teacher_profile_id == $actor->teacherProfile->id && $a->confirmation_status !== 'declined'));
        }
        // Resolve provisional IDs only inside the same authorized schedule scope.
        if ($id) {
            $rows = $rows->whereStrict('uuid', $id);
        }
        abort_if($id && ! $rows->count(), 404);
        return [$rows, $grades];
    }

    private function owner(Request $request): array
    {
        return ['owner_type' => $this->actor($request) instanceof Siswa ? 'siswa' : 'user', 'owner_id' => $this->actor($request)->id];
    }

    private function available(TeacherScheduleSession $row): bool
    {
        return $row->targets !== null && now('Asia/Jakarta')->format('Y-m-d H:i:s') >= $row->session_date->toDateString().' '.KbmPlanner::clock($row->end_time);
    }

    public function schedule(Request $request): array
    {
        return $this->listing($request, null, true);
    }

    public function sessions(Request $request, ?string $id = null): array
    {
        return $this->listing($request, $id, false);
    }

    protected function listing(Request $request, ?string $id, bool $shared, bool $summary = false): array
    {
        $role = $this->role($request);
        $input = $request->validate(['month' => ['sometimes', 'date_format:Y-m', 'starts_with:2026-12,2027-']]);
        [$rows, $grades] = $this->visible($request, $shared ? 'shared' : $role, $id, $id ? null : ($input['month'] ?? null));
        $entries = $shared || $summary ? [] : DB::table('kbm_journals')->where($this->owner($request))->where('role', $role)
            ->whereIn('lesson_id', $rows->pluck('uuid'))->pluck('entry', 'lesson_id');
        $rooms = [];
        foreach (DB::table('kbm_plans')->whereIn('id',$rows->pluck('plan_id')->filter()->unique())->pluck('settings') as $json) {
            $rooms += json_decode($json,true)['published_rooms'] ?? [];
        }
        $profile = !$shared && $role === 'guru' ? $this->actor($request)->teacherProfile->id : null;
        $data = $rows->map(function ($row) use ($grades, $entries, $shared, $summary, $rooms, $profile) {
            $own = $profile ? $row->assignments->firstWhere('teacher_profile_id', $profile) : null;
            $grades = array_values(array_intersect($grades, KbmGroups::grades($row->rombel)));
            $main = $row->mainAssignment();
            $date = $row->session_date->toDateString();
            $start = substr(KbmPlanner::clock($row->start_time), 0, 5);
            $targets = array_values(array_filter(json_decode($row->targets ?? '[]', true), fn ($t) => in_array($t['grade'], $grades, true)));
            $positions = $row->minutes ? KbmTargets::positions(json_decode($row->minutes, true), $targets,
                $grades) : [];
            return [
                'id' => $row->uuid, 'date' => $date, 'semester' => $row->session_date->month > 6 ? 1 : 2,
                'grades' => $grades, 'rombel' => $row->rombel, 'start_time' => $start, 'end_time' => substr($row->end_time, 0, 5),
                'teacher' => $main?->confirmation_status === 'declined' ? null : $main?->teacher?->publicDisplayName(),
                'positions' => $shared ? array_map(fn ($p) => ['pos' => $p['pos'], 'minutes' => $p['minutes']], $positions) : $positions,
            ] + ($own ? [
                'assignment_id' => (int) $own->id, 'confirmation_status' => $own->confirmation_status,
                'expected_date' => $date, 'expected_start_time' => $start,
            ] : []) + (isset($rooms[$row->uuid]) ? ['room'=>$rooms[$row->uuid]] : []) + ($shared || $summary ? [] : [
                'targets' => array_map([KbmAcademic::class,'present'], $targets),
                'can_submit' => $this->available($row),
                'journal' => isset($entries[$row->uuid]) ? json_decode(Crypt::decryptString($entries[$row->uuid]), true) : null,
            ]);
        });
        return ['role' => $role, 'data' => $id ? $data->first() : $data];
    }

    public function room(Request $request, string $id, KbmRoom $room): array
    {
        $role = $this->role($request);
        abort_unless($role === 'guru', 403);
        return DB::transaction(function () use ($request, $role, $id, $room) {
            [$rows, $grades] = $this->visible($request, $role, $id);
            $row = $rows->first();
            abort_unless($row->minutes, 404);
            if ($request->isMethod('put')) {
                return ['data' => $room->save($request, $row)];
            }
            return ['data' => $room->report($request, $row, $role, $grades, $this->actor($request)->getKey())];
        });
    }

    public function progress(Request $request, string $id, KbmRoom $room): array
    {
        $role = $this->role($request);
        abort_if($role === 'guru', 403);
        [$rows, $grades] = $this->visible($request, $role, $id);
        abort_unless($rows->first()->minutes, 404);
        return ['data' => $room->report($request, $rows->first(), $role, $grades, $this->actor($request)->getKey())];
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
