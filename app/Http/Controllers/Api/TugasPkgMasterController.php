<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\TugasPkgMasterResource;
use App\Models\Karakter;
use App\Models\User;
use App\Services\CreateTugasPkgMaster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TugasPkgMasterController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $pagination = $request->validate([
            'page' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['sometimes', 'required', 'integer', 'min:1', 'max:100'],
        ]);

        $tasks = Karakter::query()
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

    private function ensureAdmin(Request $request): void
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->isActive() && $user->isAdmin(), 403,
            'Hanya admin aktif yang dapat mengakses master Tugas PKG.');
    }
}
