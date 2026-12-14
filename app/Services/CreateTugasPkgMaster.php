<?php

namespace App\Services;

use App\Models\Karakter;
use App\Support\TugasPkgKarakterLuhurLink;
use Illuminate\Http\Request;

class CreateTugasPkgMaster
{
    public function create(Request $request): Karakter
    {
        return Karakter::create($this->validated($request));
    }

    public function edit(Request $request, Karakter $task): Karakter
    {
        $task->update($this->validated($request, $task));

        return $task;
    }

    private function validated(Request $request, ?Karakter $task = null): array
    {
        $rules = [
            'nama' => ['required', 'string', 'max:255', \Illuminate\Validation\Rule::unique('karakter', 'nama')->ignore($task?->id)],
            'karakter_luhur_id' => TugasPkgKarakterLuhurLink::rules($task?->karakter_luhur_id),
            'deskripsi' => 'nullable|string|max:1000',
            'kategori' => 'required|in:harian,mingguan,bulanan',
            'tanggal_mulai' => 'nullable|date',
            'tanggal_selesai' => 'nullable|date|after_or_equal:tanggal_mulai',
            'poin' => 'required|integer|min:1|max:1000',
            'jenis_penyelesaian' => 'required|in:checklist,teks,klik',
            'target_teks' => 'nullable|string|max:1000',
            'target_klik' => 'required_if:jenis_penyelesaian,klik|nullable|integer|min:1|max:10000',
            'allows_photo_proof' => 'nullable|boolean',
            'photo_proof_bonus_points' => 'nullable|integer|min:0|max:1000',
            'photo_proof_instruction' => 'nullable|string|max:1000',
            'allows_voice_note_proof' => 'nullable|boolean',
            'voice_note_bonus_points' => 'nullable|integer|min:0|max:1000',
            'voice_note_instruction' => 'nullable|string|max:1000',
            'proof_requirement' => 'nullable|in:optional,required_any',
            'voice_note_max_seconds' => 'nullable|integer|min:1|max:1800',
        ];

        $data = $request->all();
        if ($task) {
            $rules['is_active'] = 'required|boolean';
            $data += $task->getAttributes();
        }
        $validated = validator($data, $rules)->validate();
        $validated['is_active'] ??= true;
        $validated['allows_photo_proof'] = (bool) ($validated['allows_photo_proof'] ?? false);
        $validated['allows_voice_note_proof'] = (bool) ($validated['allows_voice_note_proof'] ?? false);
        $validated['proof_requirement'] ??= 'optional';
        $validated['photo_proof_bonus_points'] ??= 0;
        $validated['voice_note_bonus_points'] ??= 0;

        if ($validated['jenis_penyelesaian'] !== 'teks') {
            $validated['target_teks'] = null;
        }
        if ($validated['jenis_penyelesaian'] !== 'klik') {
            $validated['target_klik'] = null;
        }
        if (! $validated['allows_photo_proof']) {
            $validated['photo_proof_bonus_points'] = 0;
            $validated['photo_proof_instruction'] = null;
        }
        if (! $validated['allows_voice_note_proof']) {
            $validated['voice_note_bonus_points'] = 0;
            $validated['voice_note_instruction'] = null;
            $validated['voice_note_max_seconds'] = null;
        }
        if (! $validated['allows_photo_proof'] && ! $validated['allows_voice_note_proof']) {
            $validated['proof_requirement'] = 'optional';
        }

        return $validated;
    }
}
