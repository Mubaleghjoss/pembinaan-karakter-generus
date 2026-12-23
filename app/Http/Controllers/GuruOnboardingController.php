<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTeacherAvailabilityRequest;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Services\TeacherStatementDocumentService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class GuruOnboardingController extends Controller
{
    public function show(Request $request)
    {
        return response()->view('public.teacher-availability.form', [
            'onboarding' => $request->user('web')->teacherProfile,
            'rombels' => TeacherProfile::ROMBELS, 'nights' => TeacherProfile::NIGHTS,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, TeacherStatementDocumentService $documents)
    {
        abort_if($request->query->count(), 422);
        $body = $request->all();
        // Do not flash a signature to the session on validation failure.
        $request->request->remove('signature');
        $request->json()->remove('signature');
        $rules = (new StoreTeacherAvailabilityRequest())->rules();
        unset($rules['name'], $rules['kelompok'], $rules['whatsapp']);
        $rules['participation_role'][] = 'not_in:unavailable';
        foreach (['rombels', 'competencies', 'available_nights'] as $key) {
            $rules[$key][] = 'list';
            $rules[$key.'.*'][] = 'string';
            $rules[$key.'.*'][] = 'distinct';
        }
        $rules['night_priorities'][] = 'array:'.implode(',', array_keys(TeacherProfile::NIGHTS));
        foreach (['teacher_profile_id', 'user_id', 'role_id', 'is_active', 'signature_path'] as $key) {
            $rules[$key] = ['missing'];
        }
        $data = Validator::make($body, $rules)->validate();
        $priorities = array_map('intval', $data['night_priorities']);
        $order = array_values($priorities);
        sort($order);
        if (array_diff($data['available_nights'], array_keys($priorities)) || $order !== range(1, count($data['available_nights']))) {
            throw ValidationException::withMessages(['night_priorities' => 'Urutkan setiap malam pilihan mulai dari 1 tanpa duplikasi.']);
        }
        $data['night_priorities'] = $priorities;
        $data['monthly_limit'] = $data['monthly_limit'] === '4_plus' ? null : (int) $data['monthly_limit'];
        $path = $documents->storeSignature($data['signature'], requireInk: true);
        unset($data['signature'], $data['consent']);
        $saved = false;
        try {
            DB::transaction(function () use ($request, $path, $data) {
                $actor = User::lockForUpdate()->findOrFail($request->user('web')->id);
                $actor->setRelation('role', $actor->role()->lockForUpdate()->first());
                abort_unless($actor->isGuru() && $actor->role?->is_active && $actor->isActive() && !$actor->isLocked()
                    && !$actor->must_change_password && $actor->password_changed_at, 403);
                $profile = $actor->teacherProfile()->lockForUpdate()->firstOrFail();
                abort_unless($profile->pendingStatement() && !$profile->signature_path
                    && $profile->is($request->user('web')->teacherProfile), 409);
                abort_unless($profile->update($data + [
                    'signature_path' => $path, 'consent_version' => 'v1', 'consented_at' => now(),
                    'submitted_at' => now(), 'is_active' => true,
                ]), 500);
            }, 3);
            $saved = true;
        } catch (QueryException) {
            abort(503, 'Kesediaan tidak dapat disimpan.');
        } finally {
            if (!$saved) $documents->deleteSignature($path);
        }
        return redirect()->route('guru.dashboard')->with('success', 'Pernyataan kesediaan tersimpan.');
    }
}
