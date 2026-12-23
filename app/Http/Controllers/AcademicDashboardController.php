<?php

namespace App\Http\Controllers;

use App\Models\TeacherScheduleSession;
use App\Support\OperationalMobileNavigation;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AcademicDashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        return $this->index($request);
    }

    public function index(Request $request): Response
    {
        $admin = $request->user('web');
        abort_unless($admin?->isAdmin(), 403);
        $requested = $request->query('draft');
        abort_if($request->has('draft') && ! Str::isUuid($requested), 404);

        // Match the year supported by the staff calendar and recap.
        $today = now('Asia/Jakarta');
        $month = $request->query('month', max('2027-01', min('2027-12', $today->format('Y-m'))));
        abort_unless(is_string($month) && preg_match('/^2027-(0[1-9]|1[0-2])$/D', $month), 422);

        $own = DB::table('kbm_plans')->where('created_by', $admin->getKey())->whereNull('published_at')
            ->whereNull('settings->period->from');
        $drafts = (clone $own)->orderByDesc('created_at')->orderByDesc('id')->get(['id', 'created_at']);
        $id = $requested ?? $drafts->first()?->id;
        $draft = null;
        if ($id !== null) {
            $snapshot = $own->where('id', $id)->value('snapshot');
            abort_if($snapshot === null, 404);
            $draft = $this->summarize(json_decode($snapshot, true));
        }

        $live = $this->liveMonth($month);
        $academicItems = app(OperationalMobileNavigation::class)->academicItems($request);

        return response()->view('academic.dashboard', compact('drafts', 'id', 'draft', 'month', 'live', 'academicItems'))
            ->header('Cache-Control', 'private, no-store');
    }

    private function summarize(mixed $snapshot): ?array
    {
        if (! is_array($snapshot['sessions'] ?? null) || ! is_array($snapshot['gaps'] ?? null)) {
            return null;
        }

        $teachers = [];
        $vacant = $withTargets = $legacy = 0;
        foreach ($snapshot['sessions'] as $session) {
            if (! is_array($session)) {
                return null;
            }
            if (isset($session['profile'])) {
                $teachers[$session['profile']] = true;
            } elseif (empty($session['teacher'])) {
                $vacant++;
            }
            if (! empty($session['targets'])) {
                $withTargets++;
            }
            if (! isset($session['minutes'], $session['targets']) || ! array_key_exists('profile', $session)) {
                $legacy++;
            }
        }

        return [
            'sessions' => count($snapshot['sessions']), 'gaps' => count($snapshot['gaps']),
            'teachers' => count($teachers), 'vacant' => $vacant,
            'withTargets' => $withTargets, 'legacy' => $legacy,
        ];
    }

    private function liveMonth(string $month): array
    {
        $start = \Illuminate\Support\Carbon::parse($month.'-01', 'Asia/Jakarta');
        // Mirror the staff calendar's legacy SMP/SMA visibility. Count sessions, not journal rows.
        $sessions = TeacherScheduleSession::query()
            ->leftJoin('kbm_lessons as lesson', 'lesson.session_id', '=', 'teacher_schedule_sessions.id')
            ->where('session_date', '>=', $start->toDateString())
            ->where('session_date', '<', $start->addMonth()->toDateString())
            ->where('status', 'scheduled')->whereHas('period', fn ($q) => $q->where('status', 'published'))
            ->where(fn ($q) => $q->whereNotNull('lesson.id')->orWhere(fn ($legacy) => $legacy
                ->whereIn('rombel', ['smp', 'sma'])
                ->whereHas('assignments', fn ($a) => $a->where('role', 'main')->where('confirmation_status', '!=', 'declined'))))
            ->select(['lesson.id as lesson_id', 'lesson.minutes'])
            ->selectSub(DB::table('kbm_journals')->selectRaw('1')->whereColumn('lesson_id', 'lesson.id')
                ->where('role', 'guru')->limit(1), 'has_journal')->get();

        return [
            'sessions' => $sessions->count(),
            'linked' => $sessions->whereNotNull('lesson_id')->count(),
            'journals' => $sessions->whereNotNull('has_journal')->count(),
            'legacy' => $sessions->whereNull('minutes')->count(),
        ];
    }
}
