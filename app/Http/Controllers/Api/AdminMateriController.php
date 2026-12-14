<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Materi;
use App\Models\MateriFolder;
use App\Models\User;
use App\Support\MateriFolderTree;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminMateriController extends Controller
{
    private function authorizeAdmin(Request $request): void
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isActive() && $user->isAdmin(), 403);
    }

    public function folders(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate(['group' => 'sometimes|in:PKG,PPG']);
        $folders = MateriFolder::query()
            ->when(isset($data['group']), fn ($q) => $q->whereIn('id', app(MateriFolderTree::class)->groupIds($data['group'])))
            ->orderBy('sort_order')->orderBy('name')->get();
        return response()->json(['data' => $folders]);
    }

    public function storeFolder(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'name' => 'required|string|max:255', 'parent_id' => 'nullable|integer|exists:materi_folders,id',
            'description' => 'nullable|string', 'sort_order' => 'sometimes|integer|min:0', 'is_active' => 'sometimes|boolean',
        ]);
        app(MateriFolderTree::class)->validateParent(isset($data['parent_id']) ? (int) $data['parent_id'] : null);
        return response()->json(['data' => MateriFolder::create($data)], 201);
    }

    public function updateFolder(Request $request, MateriFolder $folder)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255', 'parent_id' => 'sometimes|nullable|integer|exists:materi_folders,id',
            'description' => 'nullable|string', 'sort_order' => 'sometimes|integer|min:0', 'is_active' => 'sometimes|boolean',
        ]);
        if ($folder->parent_id === null && in_array($folder->name, ['PKG', 'PPG'], true) && (array_key_exists('parent_id', $data) || array_key_exists('name', $data))) {
            throw ValidationException::withMessages(['folder' => 'Folder utama tidak dapat dipindahkan atau diubah namanya.']);
        }
        if (array_key_exists('parent_id', $data) && $data['parent_id'] !== null && in_array((int) $data['parent_id'], app(MateriFolderTree::class)->folderAndDescendantIds($folder->id, false), true)) {
            throw ValidationException::withMessages(['parent_id' => 'Folder tidak dapat dipindahkan ke dalam dirinya sendiri.']);
        }
        if (array_key_exists('parent_id', $data) && $data['parent_id'] != $folder->parent_id) {
            app(MateriFolderTree::class)->validateParent(isset($data['parent_id']) ? (int) $data['parent_id'] : null, $folder);
        }
        $folder->update($data);
        return response()->json(['data' => $folder->fresh()]);
    }

    public function destroyFolder(Request $request, MateriFolder $folder)
    {
        $this->authorizeAdmin($request);
        if (($folder->parent_id === null && in_array($folder->name, ['PKG', 'PPG'], true)) || $folder->children()->exists() || $folder->materi()->exists()) {
            throw ValidationException::withMessages(['folder' => 'Folder yang masih berisi tidak dapat dihapus.']);
        }
        $folder->delete();
        return response()->json(['success' => true]);
    }

    public function index(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'group' => 'sometimes|in:PKG,PPG',
            'folder_id' => 'sometimes|integer|exists:materi_folders,id',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);
        $tree = app(MateriFolderTree::class);
        $items = Materi::with('folder')
            ->when(isset($data['group']), fn ($q) => $q->whereIn('materi_folder_id', $tree->groupIds($data['group'])))
            ->when(isset($data['folder_id']), fn ($q) => $q->whereIn('materi_folder_id', $tree->folderAndDescendantIds((int) $data['folder_id'], false)))
            ->orderByDesc('id')->paginate($data['per_page'] ?? 15);
        return response()->json($items);
    }

    public function show(Request $request, Materi $materi)
    {
        $this->authorizeAdmin($request);
        return response()->json(['data' => $materi->load('folder')]);
    }

    private function validateMateri(Request $request, bool $creating): array
    {
        return $request->validate([
            'judul' => ($creating ? 'required' : 'sometimes|required').'|string|max:255',
            'materi_folder_id' => 'sometimes|nullable|integer|exists:materi_folders,id',
            'deskripsi' => 'sometimes|nullable|string', 'bulan' => 'sometimes|nullable|date',
            'calendar_date' => 'sometimes|nullable|date', 'is_active' => 'sometimes|boolean',
            'video_url' => 'sometimes|nullable|url|max:2048',
        ]);
    }

    public function store(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $this->validateMateri($request, true);
        if ($request->has('pdf') || $request->is('*/materi') && str_starts_with((string) $request->header('Content-Type'), 'multipart/')) {
            if ($request->boolean('is_active')) {
                throw ValidationException::withMessages(['is_active' => 'Aktifkan setelah unggahan berhasil.']);
            }
            $data['is_active'] = false;
            $data['pdf_path'] = [$this->storePdf($request) + ['name' => Materi::pdfFileNameForTitle($data['judul'])]];
        }
        $data['created_by'] = $request->user()->id;
        return response()->json(['data' => Materi::create($data)], 201);
    }

    private function storePdf(Request $request): array
    {
        $file = $request->validate(['pdf' => 'bail|required|file|max:10240|mimes:pdf'])['pdf'];
        $size = $file->getSize();
        $stream = fopen($file->getPathname(), 'rb');
        abort_if($stream === false, 500);
        try {
            $header = fread($stream, 8);
            $length = min(2048, $size);
            $tail = fseek($stream, -$length, SEEK_END) === 0 ? fread($stream, $length) : false;
            $offset = is_string($tail) && preg_match('/startxref\s+([0-9]+)\s+%%EOF[\x00\x09\x0a\x0c\x0d\x20]*\z/', $tail, $xref) ? (int) $xref[1] : 0;
            $start = $offset >= 8 && $offset < $size && fseek($stream, $offset) === 0 ? fread($stream, 2048) : false;
            if (!is_string($header) || !preg_match('/\A%PDF-[12]\.[0-9]\z/', $header)
                || !is_string($start) || !preg_match('~\A(?:xref\s+\d+\s+\d+|\d+\s+\d+\s+obj\b(?:(?!\bstream\b).)*/Type\s*/XRef\b)~s', $start)) {
                throw ValidationException::withMessages(['pdf' => 'Berkas harus berupa PDF yang valid.']);
            }
        } finally {
            fclose($stream);
        }
        $path = $file->storeAs('materi/pdf', Str::uuid().'.pdf', 'public');
        abort_if(!$path, 500, 'Berkas PDF tidak dapat disimpan.');
        return ['path' => $path, 'original_name' => $file->getClientOriginalName(), 'size' => $size, 'uploaded_at' => now()->toDateTimeString()];
    }

    public function replacePdf(Request $request, Materi $materi)
    {
        $this->authorizeAdmin($request);
        $pdf = $this->storePdf($request);
        $updated = DB::transaction(function () use ($materi, $pdf) {
            $row = Materi::query()->lockForUpdate()->findOrFail($materi->id);
            $files = $row->pdf_path;
            // Never discard malformed legacy references by treating them as an empty list.
            abort_if($row->getRawOriginal('pdf_path') !== null && (!is_array($files) || !array_is_list($files)), 409);
            $files ??= [];
            $old = is_array($files[0] ?? null) ? $files[0] : [];
            $files[0] = $pdf + $old + ['name' => Materi::pdfFileNameForTitle($row->judul, 0, max(1, count($files)))];
            $row->update(['pdf_path' => $files]);
            return $row;
        }, 3);
        return response()->json(['data' => $updated]);
    }

    public function update(Request $request, Materi $materi)
    {
        $this->authorizeAdmin($request);
        $materi->update($this->validateMateri($request, false));
        return response()->json(['data' => $materi->fresh()]);
    }

    public function destroy(Request $request, Materi $materi)
    {
        $this->authorizeAdmin($request);
        // Deactivate rather than delete, preserving attachments and linked records.
        $materi->update(['is_active' => false]);
        return response()->json(['success' => true]);
    }
}
