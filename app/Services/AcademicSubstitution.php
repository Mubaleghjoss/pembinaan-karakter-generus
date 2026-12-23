<?php

namespace App\Services;

use App\Models\ScheduleReminder;
use App\Models\TeacherProfile;
use App\Models\TeacherScheduleAssignment;
use App\Models\TeacherScheduleRequest;
use App\Models\TeacherScheduleSession;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AcademicSubstitution
{
    public function recommend(TeacherScheduleRequest $item, bool $mobile = false): Collection
    {
        return $this->eligible($item, null, $mobile);
    }

    public function hasActivity(int $sessionId, bool $lock = false, ?string $webRole = null): bool
    {
        $lesson = DB::table('kbm_lessons')->where('session_id', $sessionId)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if (!$lesson) {
            return false;
        }
        if ($webRole !== null && (!$lesson->minutes || $webRole !== 'main')) {
            return true;
        }
        foreach (['kbm_duties', 'kbm_assessments', 'kbm_deliveries', 'kbm_journals'] as $table) {
            if (DB::table($table)->where('lesson_id', $lesson->id)->when($lock, fn ($q) => $q->lockForUpdate())->first()) {
                return true;
            }
        }
        return false;
    }

    private function upcoming(TeacherScheduleSession $session): bool
    {
        return $session->status === 'scheduled' && $session->period->status === 'published'
            && $session->session_date->toDateString().' '.KbmPlanner::clock($session->start_time) > now('Asia/Jakarta')->toDateTimeString();
    }

    private function eligible(TeacherScheduleRequest $item, ?int $candidate, bool $mobile): Collection
    {
        $slot = $item->assignment;
        $session = $slot->session;
        if ($item->status !== TeacherScheduleRequest::STATUS_PENDING || $slot->teacher_profile_id != $item->teacher_profile_id
            || !$this->upcoming($session)) {
            return collect();
        }

        $lock = fn ($query) => $candidate === null ? $query : $query->lockForUpdate();
        if (($mobile && $slot->confirmation_status !== 'declined')
            || $this->hasActivity($session->id, $candidate !== null, $mobile ? null : $slot->role)) {
            return collect();
        }

        $profiles = $lock(TeacherProfile::eligible()->when($candidate !== null, fn ($q) => $q->whereKey($candidate)))
            ->with(['user' => fn ($q) => $lock($q)->when($mobile, fn ($users) => $users->with('role'))])->get();
        $date = $session->session_date->toDateString();
        $month = $session->session_date->copy()->startOfMonth();
        $weekday = strtolower($session->session_date->englishDayOfWeek);
        $levels = array_unique(array_map(fn ($grade) => substr($grade, 0, 3), KbmGroups::grades($session->rombel))) ?: [$session->rombel];
        $start = KbmPlanner::clock($session->start_time);
        $end = KbmPlanner::clock($session->end_time);
        $busy = $loads = $rpp = [];
        if ($mobile) {
            $busy = array_fill_keys($lock($slot->requests()->where('request_type', TeacherScheduleRequest::TYPE_UNABLE)
                ->where('status', TeacherScheduleRequest::STATUS_APPROVED))->pluck('teacher_profile_id')->all(), true);
        }
        $sessions = $lock(TeacherScheduleSession::where('session_date', '>=', $month->toDateString())
            ->where('session_date', '<', $month->copy()->addMonth()->toDateString()))
            ->with(['assignments' => fn ($q) => $lock($q)])->get();
        foreach ($sessions as $other) {
            $overlap = $other->session_date->toDateString() === $date
                && KbmPlanner::clock($other->start_time) < $end && KbmPlanner::clock($other->end_time) > $start;
            foreach ($other->assignments as $assignment) {
                $id = $assignment->teacher_profile_id;
                $loads[$id] = ($loads[$id] ?? 0) + 1;
                if ($overlap || $other->is($session)) {
                    $busy[$id] = true;
                }
            }
        }
        $events = $lock(ScheduleReminder::where('source_type', ScheduleReminder::SOURCE_MATERI_RPP)
            ->where('is_active', true)->whereDate('start_date', $date))->get();
        foreach ($events as $event) {
            if (KbmPlanner::clock($event->getRawOriginal('start_time') ?: '00:00') < $end
                && KbmPlanner::clock($event->getRawOriginal('end_time') ?: '23:59') > $start) {
                $rpp[$event->source_payload['teacher_user_id'] ?? 0] = true;
            }
        }

        // Materials have no competency key. Use the requesting teacher's known skills as a proxy.
        $skills = array_intersect($item->teacher->competencies ?? [], array_keys(TeacherProfile::COMPETENCIES));
        $choices = collect();
        foreach ($profiles as $teacher) {
            $load = $loads[$teacher->id] ?? 0;
            $known = array_intersect($teacher->competencies ?? [], array_keys(TeacherProfile::COMPETENCIES));
            if ($mobile && (!$teacher->user?->isGuru() || $teacher->user->must_change_password)) {
                continue;
            }
            if (!$teacher->canServeRole($slot->role) || array_diff($levels, $teacher->rombels ?? [])
                || !in_array($weekday, $teacher->available_nights ?? [], true) || isset($busy[$teacher->id])
                || ($teacher->monthly_limit && $load >= $teacher->monthly_limit)
                || ($teacher->user_id && (isset($rpp[$teacher->user_id]) || !$teacher->user?->isActive() || $teacher->user->isLocked()))
                || (!$known && (!$mobile || $skills)) || ($skills && !in_array('all_materials', $skills, true) && !in_array('all_materials', $known, true)
                    && !array_intersect($skills, $known))) {
                continue;
            }
            $choices->put($teacher->id, [
                'name' => $mobile ? $teacher->publicDisplayName() : $teacher->name,
                'load' => $load, 'limit' => $teacher->monthly_limit,
                'priority' => $teacher->night_priorities[$weekday] ?? 9,
                'skills' => implode(', ', array_intersect_key(TeacherProfile::COMPETENCIES, array_flip($known))),
            ]);
        }

        return $choices->sortBy([['load', 'asc'], ['priority', 'asc'], ['name', 'asc']]);
    }

    public function apply(TeacherScheduleRequest $item, int $candidate, int $actor, string $note, bool $mobile = false): void
    {
        DB::transaction(function () use ($item, $candidate, $actor, $note, $mobile) {
            $current = TeacherScheduleRequest::lockForUpdate()->findOrFail($item->id);
            $slot = $current->assignment()->lockForUpdate()->firstOrFail();
            $session = $slot->session()->lockForUpdate()->firstOrFail();
            $session->setRelation('period', $session->period()->lockForUpdate()->firstOrFail());
            $slot->setRelation('session', $session);
            $current->setRelation('assignment', $slot);
            $current->setRelation('teacher', $current->teacher()->lockForUpdate()->firstOrFail());
            $choice = $this->eligible($current, $candidate, $mobile)->get($candidate);
            abort_unless($choice && $this->upcoming($session), 409, 'Permohonan atau ketersediaan berubah. Muat ulang daftar.');

            // Replacing by delete/create would cascade-delete every request for this slot.
            $lessonId = DB::table('kbm_lessons')->where('session_id', $session->id)->value('id');
            if ($lessonId) {
                DB::table('kbm_replacements')->insert([
                    'lesson_id' => $lessonId, 'previous_profile' => $slot->teacher_profile_id, 'new_profile' => $candidate,
                    'previous_state' => Crypt::encrypt(Arr::except($slot->getAttributes(), ['confirmation_token_hash', 'confirmation_token_encrypted'])),
                    'reason' => Crypt::encryptString("Permohonan #{$current->id}: ".$current->reason),
                    'admin_id' => $actor, 'created_at' => now(),
                ]);
            }
            $token = Str::random(64);
            $slot->updateQuietly([
                'teacher_profile_id' => $candidate, 'assigned_by' => $actor, 'is_locked' => true,
                'confirmation_status' => 'pending', 'confirmation_token_hash' => hash('sha256', $token),
                'confirmation_token_encrypted' => Crypt::encryptString($token), 'confirmation_requested_at' => null,
                'confirmed_at' => null, 'confirmation_note' => null, 'overload_reason' => null,
                'h3_whatsapp_opened_at' => null, 'h3_whatsapp_sent_at' => null,
                'h1_whatsapp_opened_at' => null, 'h1_whatsapp_sent_at' => null,
            ]);
            $resolution = ['resolved_by' => $actor, 'resolved_at' => now()];
            $current->update($resolution + [
                'status' => TeacherScheduleRequest::STATUS_APPROVED,
                'admin_note' => trim("Pengganti: {$choice['name']} (#{$candidate}). ".$note),
            ]);
            $slot->requests()->where('teacher_profile_id', $current->teacher_profile_id)
                ->where('status', TeacherScheduleRequest::STATUS_PENDING)->update($resolution + [
                    'status' => TeacherScheduleRequest::STATUS_REJECTED,
                    'admin_note' => "Ditutup karena pengganti sudah ditetapkan melalui #{$current->id}.",
                ]);
        }, 3);
    }
}
