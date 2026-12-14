<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TugasPkgMasterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'karakter_luhur_id' => $this->karakter_luhur_id,
            'status' => $this->whenHas('master_status'),
            'karakter_luhur' => $this->whenLoaded('karakterLuhur'),
            'nama' => $this->nama,
            'deskripsi' => $this->deskripsi,
            'kategori' => $this->kategori,
            'tanggal_mulai' => $this->tanggal_mulai?->toDateString(),
            'tanggal_selesai' => $this->tanggal_selesai?->toDateString(),
            'poin' => $this->poin,
            'is_active' => $this->is_active,
            'jenis_penyelesaian' => $this->jenis_penyelesaian,
            'target_teks' => $this->target_teks,
            'target_klik' => $this->target_klik === null ? null : (int) $this->target_klik,
            'allows_photo_proof' => $this->allows_photo_proof,
            'photo_proof_bonus_points' => $this->photo_proof_bonus_points,
            'photo_proof_instruction' => $this->photo_proof_instruction,
            'allows_voice_note_proof' => $this->allows_voice_note_proof,
            'voice_note_bonus_points' => $this->voice_note_bonus_points,
            'voice_note_instruction' => $this->voice_note_instruction,
            'proof_requirement' => $this->proof_requirement,
            'voice_note_max_seconds' => $this->voice_note_max_seconds,
        ];
    }
}
