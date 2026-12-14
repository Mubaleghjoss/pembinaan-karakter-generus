<?php

namespace App\Services;

use App\Models\PamongSiswa;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class PamongAssignmentBoardService
{
    public function version(): string
    {
        return $this->versionFromRows($this->activeRows());
    }

    public function eligiblePamong(): Builder
    {
        return User::query()->where('status', 'active')
            ->whereHas('role', fn ($query) => $query->where('name', User::ROLE_TEACHER));
    }

    /**
     * Change one explicitly selected pair without replacing anyone's roster.
     * Returns whether the pair changed.
     */
    public function setPairActive(int $pamongId, int $studentId, bool $active, User $admin, ?array $expectedOwners = null): bool
    {
        return DB::transaction(function () use ($pamongId, $studentId, $active, $admin, $expectedOwners): bool {
            // Lock the student even when the pivot does not yet exist. This also
            // serializes against graduation (which updates the student first).
            if (! Siswa::query()->active()->lockForUpdate()->find($studentId, ['id'])) {
                throw ValidationException::withMessages(['siswa_id' => 'Pilih Generus aktif.']);
            }

            if (! $this->eligiblePamong()->lockForUpdate()->find($pamongId, ['id'])) {
                throw ValidationException::withMessages(['pamong_id' => 'Pilih akun Pamong aktif.']);
            }

            if (! $active) {
                return $this->endAssignments($studentId, [$pamongId], $admin) > 0;
            }

            $owners = PamongSiswa::active()->where('siswa_id', $studentId)->orderBy('pamong_id')
                ->lockForUpdate()->pluck('pamong_id')->map(fn ($id) => (int) $id)->all();
            $others = array_diff($owners, [$pamongId]);
            if ($expectedOwners !== null) {
                $expectedOwners = array_map('intval', $expectedOwners);
                sort($expectedOwners);
                abort_if($owners !== $expectedOwners || ! $others, 409, 'Binaan sudah berubah. Periksa kembali pamong saat ini.');
            } elseif ($others) {
                abort(409, 'Generus sudah dibina pamong lain. Konfirmasi pemindahan terlebih dahulu.');
            }
            $this->checkGroup($studentId, $pamongId);
            if ($others) {
                $this->endAssignments($studentId, $others, $admin);
            }
            if (in_array($pamongId, $owners, true)) {
                return (bool) $others;
            }
            $this->activatePair($studentId, $pamongId);

            return true;
        }, 3);
    }

    /**
     * @param  array<int, array{siswa_id: int, pamong_ids: array<int, int>}>  $studentAssignments
     * @return array{version: string, affected_students: int, added: int, ended: int}
     */
    public function update(array $studentAssignments, User $admin, string $expectedVersion): array
    {
        return DB::transaction(function () use ($studentAssignments, $admin, $expectedVersion): array {
            // Lock even students with no pivot yet, in deterministic order, before checking the board snapshot.
            Siswa::query()->whereKey(array_column($studentAssignments, 'siswa_id'))->orderBy('id')->lockForUpdate()->get(['id']);
            $lockedRows = PamongSiswa::query()
                ->whereNull('ended_at')
                ->orderBy('pamong_id')
                ->orderBy('siswa_id')
                ->lockForUpdate()
                ->get(['id', 'pamong_id', 'siswa_id']);

            $currentVersion = $this->versionFromRows($lockedRows);

            if (! hash_equals($currentVersion, $expectedVersion)) {
                throw new PamongAssignmentVersionConflict($currentVersion);
            }

            $studentIds = collect($studentAssignments)
                ->pluck('siswa_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();
            $requestedPamongIds = collect($studentAssignments)
                ->flatMap(fn (array $assignment) => $assignment['pamong_ids'] ?? [])
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            $validStudentIds = Siswa::query()
                ->active()
                ->whereKey($studentIds)
                ->pluck('id');

            if ($validStudentIds->count() !== $studentIds->count()) {
                throw ValidationException::withMessages([
                    'students' => 'Hanya Generus aktif yang dapat dimasukkan ke Binaan Pamong.',
                ]);
            }

            $validPamongIds = $this->eligiblePamong()->whereKey($requestedPamongIds)->pluck('id');

            if ($validPamongIds->count() !== $requestedPamongIds->count()) {
                throw ValidationException::withMessages([
                    'students' => 'Tujuan Binaan harus menggunakan akun Pamong yang masih aktif.',
                ]);
            }

            $added = 0;
            $ended = 0;

            foreach ($studentAssignments as $assignment) {
                $studentId = (int) $assignment['siswa_id'];
                $desiredPamongIds = collect($assignment['pamong_ids'] ?? [])
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();
                if ($desiredPamongIds->count() > 1) {
                    throw ValidationException::withMessages(['students' => 'Satu Generus hanya boleh memiliki satu Pamong.']);
                }
                if ($desiredPamongIds->isNotEmpty()) {
                    $this->checkGroup($studentId, $desiredPamongIds->first());
                }
                $currentPamongIds = PamongSiswa::query()
                    ->where('siswa_id', $studentId)
                    ->whereNull('ended_at')
                    ->pluck('pamong_id');
                $toEnd = $currentPamongIds->diff($desiredPamongIds)->values();
                $toAdd = $desiredPamongIds->diff($currentPamongIds)->values();

                if ($toEnd->isNotEmpty() && $desiredPamongIds->isNotEmpty()) {
                    $expected = collect($assignment['expected_pamong_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values();
                    if ($expected->all() !== $currentPamongIds->map(fn ($id) => (int) $id)->sort()->values()->all()) {
                        throw new PamongAssignmentVersionConflict($currentVersion);
                    }
                }
                if ($toEnd->isNotEmpty()) {
                    $ended += $this->endAssignments($studentId, $toEnd->all(), $admin);
                }

                foreach ($toAdd as $pamongId) {
                    $this->activatePair($studentId, $pamongId);
                    $added++;
                }
            }

            return [
                'version' => $this->version(),
                'affected_students' => $studentIds->count(),
                'added' => $added,
                'ended' => $ended,
            ];
        }, 3);
    }

    private function checkGroup(int $studentId, int $pamongId): void
    {
        if (! Schema::hasTable('kelompok_binaan_anggota')) {
            return;
        }
        $group = DB::table('kelompok_binaan_anggota')->where('siswa_id', $studentId)->lockForUpdate()->first();
        if ($group) {
            $owner = DB::table('kelompok_binaan')->where('id', $group->kelompok_binaan_id)
                ->whereNull('archived_at')->lockForUpdate()->value('pamong_id');
            if ($owner !== null && (int) $owner !== $pamongId) {
                throw ValidationException::withMessages(['siswa_id' => 'Pamong kelompok berbeda. Lepaskan anggota di Kelompok Binaan terlebih dahulu.']);
            }
        }
    }

    private function activatePair(int $studentId, int $pamongId): void
    {
        // The unique pair must be reused. Archive its previous interval before reopening it.
        $pair = PamongSiswa::where('siswa_id', $studentId)->where('pamong_id', $pamongId)->lockForUpdate()->first();
        if (! $pair) {
            PamongSiswa::create(['pamong_id' => $pamongId, 'siswa_id' => $studentId]);
        } elseif ($pair->ended_at !== null) {
            DB::table('binaan_history')->insert([
                'siswa_id' => $studentId, 'pamong_id' => $pamongId, 'started_at' => $pair->created_at,
                'ended_at' => $pair->ended_at, 'ended_by' => $pair->ended_by,
            ]);
            $pair->forceFill(['created_at' => now(), 'ended_at' => null, 'ended_by' => null])->save();
        }
    }

    private function endAssignments(int $studentId, array $pamongIds, User $admin): int
    {
        return PamongSiswa::query()->active()
            ->where('siswa_id', $studentId)->whereIn('pamong_id', $pamongIds)
            ->update(['ended_at' => now(), 'ended_by' => $admin->id]);
    }

    private function activeRows(): Collection
    {
        return PamongSiswa::query()
            ->whereNull('ended_at')
            ->orderBy('pamong_id')
            ->orderBy('siswa_id')
            ->get(['pamong_id', 'siswa_id']);
    }

    private function versionFromRows(Collection $rows): string
    {
        return hash('sha256', $rows
            ->map(fn (PamongSiswa $assignment) => $assignment->pamong_id.':'.$assignment->siswa_id)
            ->implode('|'));
    }
}
