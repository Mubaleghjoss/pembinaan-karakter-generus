<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\KelompokBinaan;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdminKelompokBinaanController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate(['status' => 'sometimes|in:active,archived,all', 'q' => 'nullable|string|max:120']);
        $query = KelompokBinaan::query()->with('pamong:id,name,status')->withCount('anggota');
        match ($data['status'] ?? 'active') {
            'active' => $query->whereNull('archived_at'),
            'archived' => $query->whereNotNull('archived_at'),
            'all' => null,
        };
        if (filled($data['q'] ?? null)) {
            $query->where('nama', 'like', '%'.$data['q'].'%');
        }

        return $this->page($query->orderBy('nama')->orderBy('id')->paginate($this->perPage($request)), $this->groupPayload(...));
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate(['nama' => 'required|string|max:120', 'pamong_id' => 'required|integer|min:1']);
        $group = DB::transaction(function () use ($data) {
            $this->lockEligiblePamong($data['pamong_id']);

            return KelompokBinaan::create($data);
        }, 3);

        return $this->groupResponse($group, 201);
    }

    public function update(Request $request, int $kelompok): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate(['nama' => 'sometimes|required|string|max:120', 'pamong_id' => 'sometimes|required|integer|min:1']);
        $group = DB::transaction(function () use ($kelompok, $data) {
            if (isset($data['pamong_id'])) {
                $this->lockEligiblePamong($data['pamong_id']);
            }
            $group = KelompokBinaan::query()->lockForUpdate()->findOrFail($kelompok);
            $this->requireOpen($group);
            if (isset($data['pamong_id']) && (int) $data['pamong_id'] !== (int) $group->pamong_id) {
                abort_if(DB::table('kelompok_binaan_anggota')->where('kelompok_binaan_id', $group->id)->lockForUpdate()->first(),
                    409, 'Lepaskan semua anggota sebelum mengganti pamong kelompok.');
            }
            $group->update($data);

            return $group;
        }, 3);

        return $this->groupResponse($group);
    }

    public function archive(Request $request, int $kelompok): JsonResponse
    {
        $this->authorizeAdmin($request);
        $group = DB::transaction(function () use ($kelompok) {
            $group = KelompokBinaan::query()->lockForUpdate()->findOrFail($kelompok);
            if ($group->archived_at === null) {
                $group->update(['archived_at' => now()]);
            }

            return $group;
        }, 3);

        return $this->groupResponse($group);
    }

    public function members(Request $request, int $kelompok): JsonResponse
    {
        $this->authorizeAdmin($request);
        $group = KelompokBinaan::findOrFail($kelompok);
        $query = $group->anggota()->select('siswa.id', 'siswa.nama', 'siswa.nis', 'siswa.school_grade');
        $this->filterStudents($request, $query);

        return $this->page($query->orderBy('siswa.nama')->orderBy('siswa.id')->paginate($this->perPage($request)), $this->studentPayload(...));
    }

    public function assign(Request $request, int $kelompok): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'siswa_id' => 'required|integer|min:1',
            'expected_group_id' => 'sometimes|integer|min:1',
            'target_pamong_id' => 'sometimes|integer|min:1',
            'confirmed' => 'required_with:expected_group_id|boolean',
        ]);
        $studentId = (int) $data['siswa_id'];
        DB::transaction(function () use ($kelompok, $studentId, $data) {
            // Same student -> membership -> group lock order as task review.
            if (! Siswa::active()->select('id')->lockForUpdate()->find($studentId)) {
                throw ValidationException::withMessages(['siswa_id' => 'Pilih siswa aktif yang tersedia.']);
            }
            $query = DB::table('kelompok_binaan_anggota')->where('siswa_id', $studentId);
            $membership = $query->lockForUpdate()->first();
            $group = KelompokBinaan::query()->lockForUpdate()->findOrFail($kelompok);
            $this->requireOpen($group);

            abort_if(isset($data['target_pamong_id']) && (int) $data['target_pamong_id'] !== (int) $group->pamong_id,
                409, 'Pamong tujuan berubah. Muat ulang kelompok.');
            if (isset($data['expected_group_id'])) {
                abort_unless($membership && (int) $membership->kelompok_binaan_id === (int) $data['expected_group_id']
                    && $data['confirmed'] && isset($data['target_pamong_id']), 409, 'Keanggotaan berubah. Muat ulang kelompok.');
            }
            $this->lockEligiblePamong($group->pamong_id);
            abort_if(DB::table('pamong_siswa')->where('siswa_id', $studentId)->whereNull('ended_at')
                ->where('pamong_id', '!=', $group->pamong_id)->lockForUpdate()->first(),
                409, 'Pamong berbeda. Periksa Atur Binaan sebelum menambah anggota.');
            if (! $membership) {
                DB::table('kelompok_binaan_anggota')->insert([
                    'siswa_id' => $studentId, 'kelompok_binaan_id' => $group->id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            } elseif ((int) $membership->kelompok_binaan_id !== (int) $group->id) {
                $old = KelompokBinaan::query()->lockForUpdate()->findOrFail($membership->kelompok_binaan_id);
                abort_if(($old->archived_at === null) !== isset($data['expected_group_id']), 409, 'Keanggotaan berubah. Muat ulang kelompok.');
                $this->archiveMembership($old, $membership);
                $query->update(['kelompok_binaan_id' => $group->id, 'created_at' => now(), 'updated_at' => now()]);
            }
        }, 3);

        return response()->json(['success' => true, 'data' => ['siswa_id' => $studentId, 'kelompok_binaan_id' => $kelompok]]);
    }

    public function remove(Request $request, int $kelompok, int $siswa): JsonResponse
    {
        $this->authorizeAdmin($request);
        DB::transaction(function () use ($kelompok, $siswa) {
            Siswa::query()->select('id')->lockForUpdate()->findOrFail($siswa);
            $query = DB::table('kelompok_binaan_anggota')->where('siswa_id', $siswa);
            $membership = $query->lockForUpdate()->first();
            $group = KelompokBinaan::query()->lockForUpdate()->findOrFail($kelompok);
            $this->requireOpen($group);
            // A stale removal for group A cannot remove a student already moved to B.
            if ($membership && (int) $membership->kelompok_binaan_id === (int) $group->id) {
                $this->archiveMembership($group, $membership);
                $query->where('kelompok_binaan_id', $group->id)->delete();
            }
        }, 3);

        return response()->json(['success' => true]);
    }

    public function pamong(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate(['q' => 'nullable|string|max:120']);
        $query = $this->eligiblePamong()->select('id', 'name');
        if (filled($data['q'] ?? null)) {
            $query->where('name', 'like', '%'.$data['q'].'%');
        }

        return $this->page($query->orderBy('name')->orderBy('id')->paginate($this->perPage($request)),
            fn (User $pamong) => ['id' => $pamong->id, 'name' => $pamong->name]);
    }

    public function siswa(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $query = Siswa::active()->select('siswa.id', 'siswa.nama', 'siswa.nis', 'siswa.school_grade')
            ->leftJoin('kelompok_binaan_anggota as anggota', 'anggota.siswa_id', '=', 'siswa.id')
            ->leftJoin('kelompok_binaan as kelompok', function ($join) {
                $join->on('kelompok.id', '=', 'anggota.kelompok_binaan_id')->whereNull('kelompok.archived_at');
            })
            ->addSelect('kelompok.id as kelompok_binaan_id', 'kelompok.nama as kelompok_binaan_nama');
        $this->filterStudents($request, $query);

        return $this->page($query->orderBy('siswa.nama')->orderBy('siswa.id')->paginate($this->perPage($request)),
            fn (Siswa $student) => $this->studentPayload($student) + [
                'kelompok_binaan_id' => $student->kelompok_binaan_id === null ? null : (int) $student->kelompok_binaan_id,
                'kelompok_binaan_nama' => $student->kelompok_binaan_nama,
            ]);
    }

    private function archiveMembership(KelompokBinaan $group, object $membership): void
    {
        DB::table('binaan_history')->insert([
            'siswa_id' => $membership->siswa_id, 'pamong_id' => $group->pamong_id, 'kelompok_id' => $group->id,
            'started_at' => $membership->created_at, 'ended_at' => $group->archived_at ?? now(),
            'ended_by' => $group->archived_at ? null : request()->user()->id,
        ]);
    }

    private function filterStudents(Request $request, $query): void
    {
        $data = $request->validate(['q' => 'nullable|string|max:120']);
        if (filled($data['q'] ?? null)) {
            $term = '%'.$data['q'].'%';
            $query->where(fn ($q) => $q->where('siswa.nama', 'like', $term)->orWhere('siswa.nis', 'like', $term));
        }
    }

    private function authorizeAdmin(Request $request): void
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isActive() && $user->isAdmin(), 403);
    }

    private function eligiblePamong()
    {
        return User::query()->where('status', 'active')->whereHas('role', fn ($role) => $role->where('name', User::ROLE_TEACHER));
    }

    private function lockEligiblePamong(int $id): void
    {
        if (! $this->eligiblePamong()->select('id')->lockForUpdate()->find($id)) {
            throw ValidationException::withMessages(['pamong_id' => 'Pilih pamong aktif yang tersedia.']);
        }
    }

    private function requireOpen(KelompokBinaan $group): void
    {
        abort_if($group->archived_at !== null, 409, 'Kelompok binaan sudah diarsipkan.');
    }

    private function perPage(Request $request): int
    {
        $data = $request->validate(['per_page' => 'sometimes|integer|min:1|max:50', 'page' => 'sometimes|integer|min:1']);

        return (int) ($data['per_page'] ?? 20);
    }

    private function page(LengthAwarePaginator $page, callable $payload): JsonResponse
    {
        return response()->json(['success' => true, 'data' => array_map($payload, $page->items()), 'meta' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    private function groupResponse(KelompokBinaan $group, int $status = 200): JsonResponse
    {
        $group->load('pamong:id,name,status')->loadCount('anggota');

        return response()->json(['success' => true, 'data' => $this->groupPayload($group)], $status);
    }

    private function groupPayload(KelompokBinaan $group): array
    {
        return [
            'id' => $group->id, 'nama' => $group->nama, 'pamong_id' => (int) $group->pamong_id,
            'pamong' => ['id' => $group->pamong->id, 'name' => $group->pamong->name, 'status' => $group->pamong->status],
            'archived_at' => $group->archived_at?->toIso8601String(), 'anggota_count' => (int) $group->anggota_count,
        ];
    }

    private function studentPayload(Siswa $student): array
    {
        return ['id' => $student->id, 'nama' => $student->nama, 'nis' => $student->nis, 'school_grade' => $student->school_grade];
    }
}
