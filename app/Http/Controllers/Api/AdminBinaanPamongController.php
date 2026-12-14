<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Siswa;
use App\Models\User;
use App\Services\PamongAssignmentBoardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

class AdminBinaanPamongController extends Controller
{
    public function pamong(Request $request, PamongAssignmentBoardService $assignments): JsonResponse
    {
        $this->admin($request);
        $filters = $this->filters($request);
        $query = $assignments->eligiblePamong()->select('id', 'name', 'username')->withCount('assignedStudents');

        if (filled($filters['search'] ?? null)) {
            $term = '%'.$filters['search'].'%';
            $query->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('username', 'like', $term));
        }

        return $this->page($query->orderBy('name')->orderBy('id')->paginate($filters['per_page'] ?? 20),
            fn (User $pamong) => [
                'pamong_id' => $pamong->id,
                'nama' => $pamong->name ?: $pamong->username,
                'username' => $pamong->username,
                'jumlah_binaan' => (int) $pamong->assigned_students_count,
            ]);
    }

    public function siswa(Request $request, string $pamong, PamongAssignmentBoardService $assignments): JsonResponse
    {
        $this->admin($request);
        $pamong = $this->pamongId($pamong);
        $filters = $this->filters($request);
        if (! $assignments->eligiblePamong()->whereKey($pamong)->exists()) {
            throw ValidationException::withMessages(['pamong_id' => 'Pilih akun Pamong aktif.']);
        }

        $query = Siswa::query()->active()->select('id', 'nama', 'nis', 'school_grade')
            ->with('pamongAssignments.pamong:id,name,username');
        $here = fn ($q) => $q->where('pamong_id', $pamong);
        $other = fn ($q) => $q->where('pamong_id', '!=', $pamong);
        $groups = \Illuminate\Support\Facades\Schema::hasTable('kelompok_binaan_anggota');
        match ($filters['filter'] ?? 'all') {
            'unassigned' => $query->doesntHave('pamongAssignments'),
            'here' => $query->whereHas('pamongAssignments', $here),
            'other' => $query->whereHas('pamongAssignments', $other),
            'conflict' => $query->where(function ($q) use ($groups) {
                $q->has('pamongAssignments', '>', 1);
                if ($groups) {
                    $q->orWhereHas('activeKelompokBinaan', fn ($group) => $group->whereExists(fn ($pairs) => $pairs
                        ->selectRaw('1')->from('pamong_siswa')->whereColumn('pamong_siswa.siswa_id', 'siswa.id')
                        ->whereNull('pamong_siswa.ended_at')->whereColumn('pamong_siswa.pamong_id', '!=', 'kelompok_binaan.pamong_id')));
                }
            }),
            default => null,
        };
        if ($groups) {
            $query->with('activeKelompokBinaan.pamong:id,name,username');
        }

        if (filled($filters['search'] ?? null)) {
            $term = '%'.$filters['search'].'%';
            $query->where(fn ($q) => $q->where('nama', 'like', $term)->orWhere('nis', 'like', $term));
        }

        return $this->page($query->orderBy('nama')->orderBy('id')->paginate($filters['per_page'] ?? 20),
            fn (Siswa $siswa) => [
                'id' => $siswa->id,
                'nama' => $siswa->nama,
                'nis' => $siswa->nis,
                'school_grade' => $siswa->school_grade,
                'is_assigned' => $siswa->pamongAssignments->contains('pamong_id', $pamong),
                'owners' => $siswa->pamongAssignments->map(fn ($pair) => [
                    'id' => (int) $pair->pamong_id, 'name' => $pair->pamong?->name ?: $pair->pamong?->username,
                ])->values(),
                'conflict' => $siswa->pamongAssignments->count() > 1 || ($groups && $siswa->activeKelompokBinaan
                    ->contains(fn ($group) => $siswa->pamongAssignments->contains(fn ($pair) => $pair->pamong_id != $group->pamong_id))),
                'group_owner' => $siswa->relationLoaded('activeKelompokBinaan') ? $siswa->activeKelompokBinaan->first()?->pamong?->only('id', 'name') : null,
            ]);
    }

    public function update(Request $request, string $pamong, PamongAssignmentBoardService $assignments): JsonResponse
    {
        $admin = $this->admin($request);
        $pamong = $this->pamongId($pamong);
        $data = $request->validate([
            'siswa_id' => 'required|integer|min:1',
            'operation' => 'required|string|in:add,end,move',
            'expected_pamong_ids' => 'required_if:operation,move|array|min:1',
            'expected_pamong_ids.*' => 'integer|min:1|distinct',
            'confirmed' => 'required_if:operation,move|accepted_if:operation,move',
        ]);
        $student = (int) $data['siswa_id'];
        $active = $data['operation'] !== 'end';
        $changed = $assignments->setPairActive($pamong, $student, $active, $admin,
            $data['operation'] === 'move' ? $data['expected_pamong_ids'] : null);

        return response()->json(['success' => true, 'data' => [
            'pamong_id' => $pamong,
            'siswa_id' => $student,
            'is_assigned' => $active,
            'changed' => $changed,
        ]]);
    }

    private function admin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isActive() && $user->isAdmin(), 403);

        return $user;
    }

    private function pamongId(string $pamong): int
    {
        return (int) validator(['pamong_id' => $pamong], ['pamong_id' => 'required|integer|min:1'])
            ->validate()['pamong_id'];
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'search' => 'nullable|string|max:120',
            'filter' => 'sometimes|in:all,unassigned,here,other,conflict',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:50',
        ]);
    }

    private function page(LengthAwarePaginator $page, callable $payload): JsonResponse
    {
        return response()->json(['success' => true, 'data' => array_map($payload, $page->items()), 'meta' => [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ]]);
    }
}
