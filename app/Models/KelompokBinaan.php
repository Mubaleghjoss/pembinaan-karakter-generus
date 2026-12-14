<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class KelompokBinaan extends Model
{
    protected $table = 'kelompok_binaan';

    protected $fillable = ['nama', 'pamong_id', 'archived_at'];

    protected $casts = ['archived_at' => 'datetime'];

    public function pamong(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pamong_id');
    }

    public function anggota(): BelongsToMany
    {
        return $this->belongsToMany(Siswa::class, 'kelompok_binaan_anggota', 'kelompok_binaan_id', 'siswa_id');
    }
}
