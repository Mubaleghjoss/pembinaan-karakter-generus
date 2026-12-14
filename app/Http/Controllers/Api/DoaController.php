<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Doa;
use App\Models\User;
use Illuminate\Http\Request;

class DoaController extends Controller
{
    public function index(Request $request)
    {
        $input = $request->validate(['q' => ['nullable', 'string', 'max:200'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $query = Doa::query();
        if (! empty($input['q'])) {
            $query->where('judul', 'like', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $input['q']).'%');
        }
        return $query->orderBy('judul')->orderBy('id')->paginate($input['per_page'] ?? 20);
    }

    public function show(Doa $doa)
    {
        return response()->json(['data' => $doa]);
    }

    public function store(Request $request)
    {
        $this->admin($request);
        return response()->json(['data' => Doa::create($this->validated($request))], 201);
    }

    public function update(Request $request, Doa $doa)
    {
        $this->admin($request);
        $doa->update($this->validated($request));
        return response()->json(['data' => $doa]);
    }

    public function destroy(Request $request, Doa $doa)
    {
        $this->admin($request);
        $doa->delete();
        return response()->noContent();
    }

    private function admin(Request $request): void
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isActive() && $user->isAdmin(), 403);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'judul' => ['required', 'string', 'max:255'],
            'arab' => ['required', 'string', 'max:20000'],
            'latin' => ['nullable', 'string', 'max:20000'],
            'arti' => ['nullable', 'string', 'max:20000'],
            'keterangan' => ['nullable', 'string', 'max:20000'],
        ]);
    }
}
