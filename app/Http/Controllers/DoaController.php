<?php

namespace App\Http\Controllers;

use App\Models\Doa;
use Illuminate\Http\Request;

class DoaController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->validate(['q' => ['nullable', 'string', 'max:200']])['q'] ?? '';
        $query = Doa::query();
        if ($search !== '') {
            $query->where('judul', 'like', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%');
        }

        return view('admin.doa.index', ['items' => $query->orderBy('judul')->orderBy('id')->paginate(20)->withQueryString(), 'search' => $search]);
    }

    public function create()
    {
        return view('admin.doa.form', ['doa' => new Doa]);
    }

    public function store(Request $request)
    {
        Doa::create($this->validated($request));

        return redirect()->route('admin.doa.index')->with('success', 'Doa berhasil ditambahkan.');
    }

    public function show(Doa $doa)
    {
        return view('admin.doa.show', compact('doa'));
    }

    public function edit(Doa $doa)
    {
        return view('admin.doa.form', compact('doa'));
    }

    public function update(Request $request, Doa $doa)
    {
        $doa->update($this->validated($request));

        return redirect()->route('admin.doa.index')->with('success', 'Doa berhasil diperbarui.');
    }

    public function destroy(Doa $doa)
    {
        $doa->delete();

        return redirect()->route('admin.doa.index')->with('success', 'Doa berhasil dihapus.');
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
