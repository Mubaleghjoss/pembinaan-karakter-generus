<?php

namespace App\Http\Controllers;

use App\Models\ScheduleReminder;
use App\Models\Siswa;
use App\Models\TeacherScheduleSession;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

final class DeskSearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user('web');
        abort_unless($user?->isAdmin() && $user->isActive() && !$user->isLocked() && !$user->must_change_password
            && ! Auth::guard('siswa')->check() && ! Auth::guard('ortu')->check(), 403);

        $term = $request->input('q');
        $groups = [];
        if (is_string($term) && mb_strlen(trim($term)) >= 2 && mb_strlen($term) <= 64
            && ! preg_match('/[%_\\\\\p{C}]/u', $term)) {
            $pattern = '%'.trim($term).'%';
            if (Route::has('desk.people')) {
                $staff = static fn (string $role) => User::where('status', 'active')
                    ->whereHas('role', fn ($query) => $query->where('name', $role));
                foreach ([
                    ['generus', 'Generus', Siswa::active(), 'nama'],
                    ['guru', 'Guru', $staff(User::ROLE_GURU), 'name'],
                    ['pamong', 'Pamong', $staff(User::ROLE_TEACHER), 'name'],
                    ['ortu', 'Orang tua', Siswa::active(), 'nama_wali'],
                    ['admin', 'Admin', $staff(User::ROLE_ADMIN), 'name'],
                ] as [$type, $label, $query, $field]) {
                    $names = $query->where($field, 'like', $pattern)->distinct()->orderBy($field)->limit(5)->pluck($field);
                    foreach ($names as $name) {
                        $groups[$label][] = [
                            'label' => $name,
                            'url' => route('desk.people', ['type' => $type, 'q' => $name], false),
                        ];
                    }
                }
            }
            if (Route::has('desk.calendar')) {
                $activities = DB::table('kbm_activities')->whereNull('cancelled_at')->where('title', 'like', $pattern)
                    ->orderByDesc('date')->limit(5)->get(['title','date']);
                $lessons = TeacherScheduleSession::where('status', 'scheduled')
                    ->whereHas('period', fn ($q) => $q->where('status', 'published'))
                    ->where(fn ($q) => $q->where('rombel', 'like', $pattern)->orWhereHas('assignments.teacher',
                        fn ($teacher) => $teacher->where('name', 'like', $pattern)))
                    ->orderByDesc('session_date')->limit(5)->get(['session_date','rombel'])
                    ->map(fn ($s) => (object) ['date'=>$s->session_date->toDateString(), 'title'=>'KBM '.strtoupper($s->rombel)]);
                foreach ($activities->concat($lessons) as $item) {
                    $groups['Kegiatan'][] = [
                        'label' => $item->date.' · '.$item->title,
                        'url' => route('desk.calendar', ['date'=>$item->date], false),
                    ];
                }
                $events = ScheduleReminder::active()->where('title', 'like', $pattern)
                    ->orderByDesc('start_date')->limit(5)->get(['title', 'start_date']);
                foreach ($events as $event) {
                    $groups['Agenda'][] = [
                        'label' => $event->start_date->format('d/m/Y').' · '.$event->title,
                        'url' => route('desk.calendar', [
                            'month' => $event->start_date->format('Y-m'), 'date' => $event->start_date->toDateString(),
                        ], false),
                    ];
                }
            }
        }

        return response()->json(['groups' => (object) $groups])->header('Cache-Control', 'private, no-store');
    }
}
