<?php

namespace App\Http\Controllers;

use App\Models\AttendanceSchedule;
use App\Models\ScheduleReminder;
use Illuminate\Http\Request;

class AttendanceScheduleController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware('pamong.permission:jadwal,view')->only(['index']);
        $this->middleware('pamong.permission:jadwal,create')->only(['create', 'store']);
        $this->middleware('pamong.permission:jadwal,edit')->only(['edit', 'update', 'activate', 'deactivate']);
        $this->middleware('pamong.permission:jadwal,delete')->only(['destroy']);
    }

    /**
     * Display the schedule settings page
     */
    public function index(Request $request)
    {
        if ($request->user()->isAdmin() && !$request->boolean('legacy')) {
            $request->session()->keep(['success', 'error']);
            return to_route('desk.calendar', ['type'=>'legacy']);
        }
        $schedules = AttendanceSchedule::latest()->get();
        $activeSchedule = AttendanceSchedule::getActiveSchedule();
        $calendarReminders = ScheduleReminder::latest()->get();

        return view('attendance-schedule.index', compact('schedules', 'activeSchedule', 'calendarReminders'));
    }

    /**
     * Show form to create new schedule
     */
    public function create(Request $request)
    {
        if ($request->user()->isAdmin() && !$request->boolean('legacy')) {
            $day = $request->validate(['date'=>'sometimes|date_format:Y-m-d'])['date'] ?? now('Asia/Jakarta')->toDateString();
            return to_route('desk.calendar', ['date'=>$day])->withFragment('new-activity');
        }
        $targetOptions = AttendanceSchedule::targetOptions();

        return view('attendance-schedule.create', compact('targetOptions'));
    }

    /**
     * Store new schedule
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'open_time' => 'required|date_format:H:i',
            'late_threshold' => 'required|date_format:H:i',
            'close_time' => 'required|date_format:H:i',
            'days' => 'required|array',
            'days.*' => 'in:monday,tuesday,wednesday,thursday,friday,saturday,sunday',
            'target_audience' => 'required|in:all,pamong,siswa',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'description' => 'nullable|string',
            'is_active' => 'boolean',
        ]);
        $validated['end_date'] = $validated['end_date'] ?? $validated['start_date'];

        $validated['is_active'] = $request->boolean('is_active');
        $this->saveSchedule(new AttendanceSchedule(), $validated);

        return redirect()->route('attendance-schedule.index')
            ->with('success', 'Jadwal presensi berhasil dibuat!');
    }

    /**
     * Show edit form
     */
    public function edit(AttendanceSchedule $attendanceSchedule)
    {
        $targetOptions = AttendanceSchedule::targetOptions();

        return view('attendance-schedule.edit', compact('attendanceSchedule', 'targetOptions'));
    }

    /**
     * Update schedule
     */
    public function update(Request $request, AttendanceSchedule $attendanceSchedule)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'open_time' => 'required|date_format:H:i',
            'late_threshold' => 'required|date_format:H:i',
            'close_time' => 'required|date_format:H:i',
            'days' => 'required|array',
            'days.*' => 'in:monday,tuesday,wednesday,thursday,friday,saturday,sunday',
            'target_audience' => 'required|in:all,pamong,siswa',
            'start_date' => $attendanceSchedule->start_date ? 'required|date' : 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'description' => 'nullable|string',
            'is_active' => 'boolean',
        ]);

        $validated['is_active'] = $request->boolean('is_active');
        // Editing hours must not collapse an unbounded recurring window to today.
        if ($attendanceSchedule->end_date) {
            $validated['end_date'] ??= $validated['start_date'] ?? $attendanceSchedule->end_date;
        }

        $this->saveSchedule($attendanceSchedule, $validated);

        return redirect()->route('attendance-schedule.index')
            ->with('success', 'Jadwal presensi berhasil diperbarui!');
    }

    /**
     * Activate a schedule
     */
    public function activate(AttendanceSchedule $attendanceSchedule)
    {
        $this->saveSchedule($attendanceSchedule, ['is_active' => true]);

        return redirect()->route('attendance-schedule.index')
            ->with('success', 'Jadwal presensi berhasil diaktifkan!');
    }

    private function saveSchedule(AttendanceSchedule $schedule, array $changes): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () use ($schedule, $changes) {
            // Merely editing an already active schedule must not disable its siblings.
            if ($changes['is_active'] && (!$schedule->exists || !$schedule->is_active)) {
                AttendanceSchedule::where('is_active', true)->when($schedule->exists, fn ($q) => $q->whereKeyNot($schedule->id))
                    ->lockForUpdate()->eachById(fn ($other) => $other->update(['is_active' => false]));
            }
            $schedule->fill($changes)->save();
        });
    }

    /**
     * Deactivate a schedule
     */
    public function deactivate(AttendanceSchedule $attendanceSchedule)
    {
        $attendanceSchedule->update(['is_active' => false]);

        return redirect()->route('attendance-schedule.index')
            ->with('success', 'Jadwal presensi berhasil dinonaktifkan!');
    }

    /**
     * Delete schedule
     */
    public function destroy(AttendanceSchedule $attendanceSchedule)
    {
        if ($attendanceSchedule->is_active) {
            return back()->with('error', 'Tidak dapat menghapus jadwal yang sedang aktif!');
        }

        $attendanceSchedule->delete();

        return redirect()->route('attendance-schedule.index')
            ->with('success', 'Jadwal presensi berhasil dihapus!');
    }
}
