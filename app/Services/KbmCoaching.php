<?php

namespace App\Services;

/** A projection of an already scoped report, never an independent evidence lookup. */
final class KbmCoaching
{
    public function steps(array $report, string $role): array
    {
        $steps = [];
        foreach ($report['details'] as $detail) {
            if ($detail['rating'] === null) {
                continue;
            }
            $open = collect($detail['tasks'])->where('done', false)->sortBy('due')->first();
            if ($open) {
                $source = 'task';
                $reason = KbmEvidence::label($open['kind']).' · tenggat '.$open['due'].'.';
                $action = match ($role) {
                    'guru' => 'Periksa hasil latihan. Tandai selesai hanya setelah diperiksa.',
                    'teacher' => 'Cek status pendampingan di pengingat sebelum menghubungi siswa. Serahkan pemeriksaan kepada guru.',
                    'admin' => 'Konfirmasi jadwal pemeriksaan dengan guru tanpa membuat tugas baru.',
                    'ortu' => 'Dampingi satu latihan dan bantu anak menunjukkan hasilnya kepada guru.',
                    'siswa' => 'Latih satu bagian lalu tunjukkan hasilnya kepada guru, meski sudah berlatih mandiri.',
                };
            } elseif ($detail['tasks']) {
                $source = 'closed';
                $reason = 'Guru telah menutup tugas penilaian ini.';
                $action = 'Gunakan hasil latihan untuk refleksi singkat, tanpa mengulang tugas.';
            } else {
                $source = 'assessment';
                $reason = "Nilai {$detail['rating']}/5 pada {$detail['rated']}.";
                $action = $detail['rating'] < 3 ? 'Ulangi satu contoh dengan panduan guru.' : 'Coba jelaskan kembali satu contoh tanpa melihat catatan.';
            }
            $steps[] = compact('source', 'reason', 'action') + ['title'=>$detail['title'], 'target'=>$detail['target'], 'due'=>$open['due'] ?? null];
        }
        $steps = collect($steps)->sortBy(fn ($step) => $step['due'] ?? '9999')->take(3)->values()->all();
        $context = $report['verified_context'] ?? [];
        if (($context['quran_days'] ?? 0) > 0) {
            $steps[] = ['source'=>'quran_days', 'title'=>'Bacaan Al-Qur’an', 'reason'=>'Hari membaca terverifikasi: '.$context['quran_days'].'.',
                'action'=>'Pilih satu ayat yang pernah dibaca untuk dibahas bersama guru.', 'target'=>null, 'due'=>null];
        }
        if (($context['task_days'] ?? 0) > 0) {
            $steps[] = ['source'=>'task_days', 'title'=>'Tugas PKG', 'reason'=>'Catatan tugas harian terverifikasi: '.$context['task_days'].'.',
                'action'=>'Pilih satu kebiasaan dari tugas tersebut untuk diterapkan saat belajar.', 'target'=>null, 'due'=>null];
        }
        return $steps;
    }
}
