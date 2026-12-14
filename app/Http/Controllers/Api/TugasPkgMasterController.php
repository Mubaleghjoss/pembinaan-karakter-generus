<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\TugasPkgMasterResource;
use App\Models\Karakter;
use App\Models\User;
use App\Services\CreateTugasPkgMaster;
use App\Support\TugasPkgKarakterLuhurLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TugasPkgMasterController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $pagination = $request->validate([
            'status' => ['sometimes', 'required', 'in:all,'.implode(',', array_keys(Karakter::MASTER_STATUSES))],
            'page' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['sometimes', 'required', 'integer', 'min:1', 'max:100'],
        ]);

        $tasks = Karakter::query()->masterStatus($pagination['status'] ?? null)
            ->with('karakterLuhur:id,nomor,nama')
            ->orderBy('nama')
            ->orderBy('id')
            ->paginate((int) ($pagination['per_page'] ?? 15), ['*'], 'page', (int) ($pagination['page'] ?? 1));

        return response()->json([
            'data' => TugasPkgMasterResource::collection($tasks->getCollection()),
            'meta' => [
                'current_page' => $tasks->currentPage(),
                'last_page' => $tasks->lastPage(),
                'per_page' => $tasks->perPage(),
                'total' => $tasks->total(),
            ],
        ]);
    }

    public function store(Request $request, CreateTugasPkgMaster $createTugasPkgMaster): JsonResponse
    {
        $this->ensureAdmin($request);

        $task = $createTugasPkgMaster->create($request);

        return response()->json(['data' => new TugasPkgMasterResource($task)], 201);
    }

    public function update(Request $request, Karakter $karakter): JsonResponse
    {
        $this->ensureAdmin($request);

        // Keep the original link-only contract for older clients.
        $validated = $request->validate([
            'karakter_luhur_id' => TugasPkgKarakterLuhurLink::rules(),
        ]);

        if (array_key_exists('karakter_luhur_id', $validated)) {
            $karakter->update($validated);
        }

        return response()->json(['data' => new TugasPkgMasterResource($karakter)]);
    }

    public function editDetails(Request $request, Karakter $karakter, CreateTugasPkgMaster $service): JsonResponse
    {
        $this->ensureAdmin($request);
        // Status-only edits must not normalize or overwrite unrelated legacy fields.
        if (array_keys($request->all()) === ['is_active']) {
            $karakter->update($request->validate(['is_active' => 'required|boolean']));
        } else {
            $request->validate(['nama' => 'required|string']);
            $service->edit($request, $karakter);
        }

        return response()->json(['data' => new TugasPkgMasterResource($karakter)]);
    }

    private function ensureAdmin(Request $request): void
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->isActive() && $user->isAdmin(), 403,
            'Hanya admin aktif yang dapat mengakses master Tugas PKG.');
    }
}
