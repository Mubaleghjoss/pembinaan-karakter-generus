<?php

namespace App\Support;

use Illuminate\Validation\Rule;

final class TugasPkgKarakterLuhurLink
{
    public const FIRST_NUMBER = 1;
    public const LAST_NUMBER = 29;

    public static function rules(?int $currentId = null): array
    {
        return [
            'sometimes', 'nullable', 'integer',
            Rule::exists('karakter_luhurs', 'id')
                ->where(fn ($query) => $query->whereBetween('nomor', [self::FIRST_NUMBER, self::LAST_NUMBER])
                    ->where(fn ($valid) => $valid->where('is_active', true)->orWhere('id', $currentId))),
        ];
    }
}
