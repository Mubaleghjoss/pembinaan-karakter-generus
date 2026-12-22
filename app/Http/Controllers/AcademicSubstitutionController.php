<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\KbmController;
use App\Models\TeacherScheduleRequest;
use App\Models\User;
use App\Services\AcademicSubstitution;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class AcademicSubstitutionController extends KbmController
{
    private function admin(Request $request): User
    {
        $actor = $request->user('web');
        abort_if(auth('siswa')->check() || auth('ortu')->check(), 403);
        abort_unless($actor instanceof User && $this->staffRole($actor) === 'admin', 403);

        return $actor;
    }

    public function index(Request $request): Response
    {
        $this->admin($request);
        $query = TeacherScheduleRequest::with(['teacher', 'assignment.teacher', 'assignment.session.period', 'resolver']);
        $pending = (clone $query)->where('status', TeacherScheduleRequest::STATUS_PENDING)
            ->oldest('id')->paginate(10, ['*'], 'pending')->withQueryString();
        $history = $query->whereIn('status', [TeacherScheduleRequest::STATUS_APPROVED, TeacherScheduleRequest::STATUS_REJECTED])
            ->latest('resolved_at')->latest('id')->paginate(20, ['*'], 'history')->withQueryString();
        $service = app(AcademicSubstitution::class);
        $choices = $pending->getCollection()->mapWithKeys(fn ($item) => [$item->id => $service->recommend($item)]);

        return response()->view('academic.substitutions', compact('pending', 'history', 'choices'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function apply(Request $request, TeacherScheduleRequest $teacherScheduleRequest): RedirectResponse
    {
        $admin = $this->admin($request);
        $data = $request->validate([
            'teacher_profile_id' => ['required', 'integer', 'min:1'],
            'admin_note' => ['nullable', 'string', 'max:500'],
        ]);
        app(AcademicSubstitution::class)->apply($teacherScheduleRequest, (int) $data['teacher_profile_id'],
            $admin->id, trim($data['admin_note'] ?? ''));

        return redirect()->route('academic.substitutions')->with('success', 'Pengganti ditugaskan. Menunggu konfirmasi guru baru.');
    }
}
