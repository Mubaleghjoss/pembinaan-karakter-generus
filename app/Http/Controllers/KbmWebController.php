<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\KbmController;
use App\Models\Siswa;
use App\Models\User;
use App\Services\KbmPlanner;
use App\Services\KbmRoom;
use App\Services\KbmTargets;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

// Only the explicitly registered Blade actions use session authentication.
final class KbmWebController extends KbmController
{
    public function callAction($method, $parameters)
    {
        $request = request();
        $this->role($request);
        try {
            $response = parent::callAction($method, $parameters);
        } catch (ValidationException $e) {
            // Never flash private form data into a shared browser session.
            $response = $this->page($request, 'error', ['message' => $e->validator->errors()->first()], 422);
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() !== 409) {
                throw $e;
            }
            $response = $this->page($request, 'error', ['message' => $e->getMessage()], 409);
        }
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    protected function actor(Request $request): User|Siswa
    {
        $guard = $request->routeIs('ortu.kbm.report') ? 'ortu' : ($request->routeIs('siswa.kbm.*') ? 'siswa' : 'web');
        return auth($guard)->user();
    }

    protected function role(Request $request): string
    {
        if ($request->routeIs('ortu.kbm.report')) {
            abort_if(auth('web')->check() || auth('siswa')->check(), 403);
            $child = $this->actor($request);
            abort_unless($child instanceof Siswa && $child->isActive() && $child->canLogin(), 403);
            return 'ortu';
        }
        $student = $request->routeIs('siswa.kbm.*');
        abort_if(auth('ortu')->check() || auth($student ? 'web' : 'siswa')->check(), 403, 'Keluar dari portal lain terlebih dahulu.');
        $actor = $this->actor($request);
        if ($student) {
            abort_unless($actor instanceof Siswa && $actor->isActive(), 403);
            return 'siswa';
        }
        abort_unless($actor instanceof User && $actor->isGuru() === $request->routeIs('guru.kbm.*'), 403);
        return $this->staffRole($actor);
    }

    private function page(Request $request, string $section, array $data, int $status = 200)
    {
        $role = $this->role($request);
        $portal = in_array($role, ['guru', 'siswa', 'ortu'], true) ? $role : 'staff';
        if (in_array($section, ['calendar','recap'], true)) {
            $data['reminders'] = $this->reminders($request)->getData(true)['data'];
            $data['scheduledCount'] = collect($data['reminders'])->where('scheduled', true)->count();
        }
        return response()->view('kbm.page', $data + compact('role', 'section') + [
            'layout' => 'layouts.'.($portal === 'staff' ? 'app' : $portal),
            'base' => $portal.'.kbm.', 'today' => now('Asia/Jakarta')->toDateString(),
            'labels' => ['quran' => 'Al-Qur’an', 'hadits' => 'Hadits', 'other' => 'Materi lain'],
        ], $status);
    }

    protected function reportRole(Request $request): string
    {
        return $this->role($request);
    }

    public function recap(Request $request, \App\Services\KbmReport $service)
    {
        $request->mergeIfMissing(['period'=>'month','date'=>max('2027-01-01', min('2027-12-31', now('Asia/Jakarta')->toDateString()))]);
        $result = parent::reports($request, $service);
        if ($request->has('format')) {
            return $result;
        }
        $data = $result->getData(true)['data'];
        return $this->page($request, 'recap', ['report'=>$data, 'filters'=>$request->only('date','period','student','grade'),
            'tables'=>\App\Services\KbmReportExport::tables($data)])->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request)
    {
        $request->validate(['kalender' => 'sometimes|in:saya,terbit', 'month' => 'sometimes|date_format:Y-m|starts_with:2027-']);
        $shared = $request->input('kalender') === 'terbit';
        $now = now('Asia/Jakarta');
        $month = $request->input('month', max('2027-01', min('2027-12', $now->format('Y-m'))));
        // Highlights span month boundaries, independently of the calendar filter.
        $year = $request->duplicate([]);
        $rows = collect($this->listing($year, null, $shared, summary: true)['data'])
            ->sortBy(fn ($s) => $s['date'].' '.$s['start_time']);
        $todayRows = $rows->where('date', $now->toDateString());
        $next = $rows->first(fn ($s) => $s['date'].' '.$s['start_time'] > $now->format('Y-m-d H:i'));
        $upcoming = $next ? $rows->where('date', $next['date'])->where('start_time', $next['start_time']) : [];
        $calendar = $rows->filter(fn ($s) => str_starts_with($s['date'], $month));
        $drafts = $this->role($request) === 'admin' ? $this->drafts($request)->getData(true)['data'] : null;
        return $this->page($request, 'calendar', compact('shared', 'month', 'todayRows', 'upcoming', 'calendar', 'drafts'));
    }

    public function show(Request $request, string $id, KbmRoom $room)
    {
        $lesson = $this->sessions($request, $id)['data'];
        $role = $this->role($request);
        $report = ! $lesson['positions'] ? null : ($role === 'guru'
            ? $this->room($request, $id, $room) : $this->progress($request, $id, $room))['data'];
        $targets = collect($report['targets'] ?? [])->keyBy('key');
        $fields = match ($role) {
            'guru' => ['notes' => 'Catatan', 'obstacles' => 'Kendala', 'follow_up' => 'Tindak lanjut'],
            'teacher' => ['observation' => 'Pengamatan'], 'admin' => ['evaluation' => 'Evaluasi'],
            'siswa' => ['reflection' => 'Refleksi'],
        };
        $duty = $report && in_array($role,['admin','guru'],true) ? $this->duty($request,$id)->getData(true)['data'] : null;
        return $this->page($request, 'lesson', compact('lesson', 'report', 'targets', 'fields', 'id','duty'));
    }

    public function attendancePage(Request $request)
    {
        return $this->page($request, 'attendance', $this->attendance($request)->getData(true)['data']);
    }

    public function saveAttendance(Request $request, string $id)
    {
        if ($request->routeIs('guru.kbm.*')) {
            $this->attendanceSubmit($this->form($request), $id);
            return to_route('guru.kbm.attendance')->with('success', 'Presensi atau pengajuan tersimpan.');
        }
        $this->attendanceReview($this->form($request), $id);
        return to_route('staff.kbm.attendance')->with('success', 'Keputusan tersimpan.');
    }

    public function saveDuty(Request $request, string $id)
    {
        $this->duty($this->form($request),$id);
        return to_route(str_replace('.duty','.show',$request->route()->getName()),$id)->with('success','Tugas diperbarui.');
    }

    public function saveContact(Request $request, string $id)
    {
        $this->contact($this->form($request),$id);
        return to_route('staff.kbm.index')->with('success','Pendampingan tercatat.');
    }

    public function saveCard(Request $request)
    {
        $this->rapor($this->form($request));
        return to_route('staff.kbm.report',$request->only('student','date')+['period'=>'semester'])->with('success','Rapor tersimpan.');
    }

    private function form(Request $request): Request
    {
        // CSRF and method spoofing have already been checked by the web stack.
        abort_if($request->query->count() || $request->isJson(), 400);
        $form = $request->duplicate([], $request->except('_token', '_method'));
        $form->setMethod($request->method());
        return $form;
    }

    public function saveJournal(Request $request, string $id)
    {
        $this->journal($this->form($request), $id);
        return to_route(str_replace('.journal', '.show', $request->route()->getName()), $id)
            ->with('success', 'Jurnal tersimpan.');
    }

    public function saveRoom(Request $request, string $id, KbmRoom $room)
    {
        $form = $this->form($request);
        if ($form->input('action') === 'assessment') {
            if ($form->has('rubric')) {
                $rubric = $form->validate(['rubric'=>'array:accuracy,fluency,independence|size:3','rubric.*'=>'required|integer|between:1,5'])['rubric'];
                $form->merge(['rating'=>(string)round(array_sum($rubric)/3)]);
            }
            $input = $form->validate(['verified' => 'required|accepted', 'rating' => 'required|string|in:1,2,3,4,5,clear']);
            $form->merge(['verified' => true, 'rating' => $input['rating'] === 'clear' ? null : (int) $input['rating']]);
        }
        $this->room($form, $id, $room);
        return to_route('guru.kbm.show', $id)->with('success', 'Entri tersimpan.');
    }

    public function wizard(Request $request, KbmTargets $targets)
    {
        return $this->page($request, 'wizard', ['catalog' => $this->catalog($request, $targets)['data'], 'grades' => KbmTargets::GRADES]);
    }

    public function draft(Request $request, KbmPlanner $planner)
    {
        abort_unless($this->role($request) === 'admin', 403);
        $form = $this->form($request);
        if ($form->has('from_draft')) {
            if ($form->has('clear_teacher')) {
                $form->validate(['confirm_clear' => 'required|accepted'], [
                    'confirm_clear.*' => 'Konfirmasikan penghapusan penugasan guru.',
                ]);
                $form->request->remove('confirm_clear');
            }
            $plotting = $form->hasAny(['pin', 'clear_teacher']);
            $plan = $this->generate($form, $planner)['data'];
            if ($plotting) {
                return redirect(route('staff.kbm.review', $plan['id']).'#plotting')
                    ->with('success', 'Plotting guru tersimpan sebagai draf baru.');
            }
            return to_route('staff.kbm.review', $plan['id']);
        }
        $form->validate(['group_lines' => 'nullable|string|max:16000', 'holidays' => 'nullable|string|max:4000', 'changes' => 'nullable|string|max:6000',
            'minutes' => 'required|array', 'material_pos' => 'sometimes|array']);
        $lines = fn ($key) => preg_split('/\R/', trim((string) $form->input($key)), -1, PREG_SPLIT_NO_EMPTY);
        $form->validate(['room_lines'=>'nullable|string|max:5000']);
        $rooms = [];
        foreach ($lines('room_lines') as $line) {
            if (!preg_match('/^(.+?)\s+(\d+)$/u',trim($line),$match)) {
                throw ValidationException::withMessages(['rooms'=>'Gunakan nama ruang diikuti kapasitas per baris.']);
            }
            $rooms[] = ['name'=>$match[1],'capacity'=>(int)$match[2]];
        }
        $form->merge(compact('rooms'));
        $groups = [];
        foreach ($lines('group_lines') as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (count($parts) !== 2 || isset($groups[$parts[0]])) {
                throw ValidationException::withMessages(['groups' => 'Gunakan satu aturan per cakupan, misalnya default 7+8,9,10+11+12']);
            }
            $groups[$parts[0]] = $parts[1];
        }
        $form->merge(compact('groups'));
        $overrides = [];
        foreach ($lines('changes') as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (count($parts) !== 4) {
                throw ValidationException::withMessages(['changes' => 'Format perubahan: 2027-01-04 40 25 25']);
            }
            $overrides[] = ['date' => array_shift($parts), 'minutes' => array_combine(array_keys(KbmTargets::DEFAULTS), $parts)];
        }
        $form->merge(['excluded_dates' => array_map('trim', $lines('holidays')), 'overrides' => $overrides,
            'material_pos' => array_filter($form->input('material_pos', []), fn ($pos) => $pos !== null)]);
        $plan = $this->generate($form, $planner)['data'];
        return to_route('staff.kbm.review', $plan['id']);
    }

    public function review(Request $request, string $id)
    {
        $plan = $this->preview($request, $id)['data'];
        $teacherCounts = collect($plan['sessions'])->pluck('teacher_key')->filter()->countBy();
        $assigned = $teacherCounts->sum();
        $seen = [];
        foreach ($plan['sessions'] as $i=>$session) {
            foreach ($session['targets'] as $j=>$target) {
                if (isset($target['key']) && !isset($seen[$target['key']])) {
                    $seen[$target['key']] = true;
                    $plan['sessions'][$i]['targets'][$j]['first_occurrence'] = true;
                }
            }
        }
        return $this->page($request, 'review', compact('plan', 'teacherCounts', 'assigned'));
    }

    public function release(Request $request, string $id, KbmPlanner $planner)
    {
        $this->publish($this->form($request), $id, $planner);
        return to_route('staff.kbm.review', $id)->with('success', 'Jadwal terbit.');
    }
}
