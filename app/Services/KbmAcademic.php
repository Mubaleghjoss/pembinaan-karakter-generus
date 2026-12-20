<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

final class KbmAcademic
{
    // Local observation prompts, never curriculum requirements. Keep existing score axes.
    public static function guide(array $unit): array
    {
        $domain = match ($unit['category'] ?? '') {
            'tajwid' => 'tajwid',
            'hafalan', 'hafalan_surat', 'hafalan_dalil' => 'hafalan',
            'praktek_ibadah', 'praktik_ibadah', 'materi_kemandirian' => 'practice',
            default => in_array($unit['pos'] ?? null, ['quran','hadits'], true) ? $unit['pos'] : 'other',
        };
        $axes = match ($domain) {
            'quran' => ['Ketepatan bacaan atau makna sesuai materi','Kelancaran membaca atau menjelaskan ayat','Kemandirian mengoreksi bacaan atau makna'],
            'tajwid' => ['Ketepatan mengenali kaidah','Kelancaran menerapkan kaidah pada contoh','Kemandirian menemukan kesalahan bacaan'],
            'hadits' => ['Ketepatan memahami isi hadits','Kelancaran menjelaskan pesan hadits','Kemandirian memberi contoh penerapan'],
            'hafalan' => ['Ketepatan lafal dan urutan','Kelancaran menyambung hafalan','Kemandirian mengingat tanpa pancingan'],
            'practice' => ['Ketepatan langkah praktik','Kelancaran melakukan rangkaian','Kemandirian menjalankan praktik'],
            default => ['Ketepatan hasil sesuai materi','Kelancaran menunjukkan pemahaman','Kemandirian menyelesaikan kegiatan'],
        };
        return ['domain'=>$domain, 'criteria'=>array_combine(['accuracy','fluency','independence'], $axes)];
    }

    public static function present(array $unit): array
    {
        foreach (['title','unit'] as $key) {
            $unit[$key] = KbmEvidence::display((string)$unit[$key]);
        }
        return $unit + ['rubric_guide'=>isset($unit['key']) ? self::guide($unit) : null];
    }

    public static function reference(array $unit, array $ref): array
    {
        $domain = self::guide($unit)['domain'];
        $type = $ref['type'];
        $source = trim($ref['source']);
        $context = trim($ref['context']);
        $from = (int)$ref['from'];
        $to = (int)$ref['to'];
        if (!$source || !$context || $from > $to || ($type === 'ayat' && $to > 286)
            || ($type === 'hadits' && in_array($domain,['quran','tajwid'],true))
            || ($type === 'ayat' && $domain === 'hadits')) {
            throw ValidationException::withMessages(['reference'=>'Periksa sumber, konteks, jenis dan urutan nomor rujukan.']);
        }
        return compact('type','source','context','from','to') + ['status'=>'manual'];
    }
}
