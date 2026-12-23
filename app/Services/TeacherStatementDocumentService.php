<?php

namespace App\Services;

use App\Models\TeacherProfile;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class TeacherStatementDocumentService
{
    public function storeSignature(string $dataUrl, bool $requireInk = false): string
    {
        $binary = $this->decodeSignature($dataUrl);
        if ($requireInk) {
            [$width, $height] = getimagesizefromstring($binary);
            abort_unless(function_exists('imagecreatefromstring'), 503, 'Pemeriksaan tanda tangan memerlukan GD.');
            $image = $width >= 16 && $height >= 16 && $width * $height <= 5000000
                ? @imagecreatefromstring($binary) : false;
            $ink = 0;
            $paper = 0;
            if ($image) {
                imagepalettetotruecolor($image);
                for ($y = 0; $y < $height; $y++) {
                    for ($x = 0; $x < $width; $x++) {
                        $pixel = imagecolorat($image, $x, $y);
                        if (($pixel >> 24) < 90 && (($pixel >> 16) & 255) < 180) {
                            $ink++;
                        } else {
                            $paper++;
                        }
                        if ($ink >= 16 && $paper >= 16) break 2;
                    }
                }
            }
            if ($ink < 16 || $paper < 16) {
                throw ValidationException::withMessages(['signature' => 'Tanda tangan kosong atau tidak valid.']);
            }
        }
        $path = 'teacher-statements/'.Str::uuid().'/tanda-tangan.png';
        $stored = Storage::disk('local')->put($path, $binary);

        if (! $stored) {
            throw ValidationException::withMessages([
                'signature' => 'Tanda tangan tidak dapat disimpan. Silakan coba kembali.',
            ]);
        }

        return $path;
    }

    public function deleteSignature(?string $path): void
    {
        if (filled($path)) {
            Storage::disk('local')->delete($path);
        }
    }

    public function response(TeacherProfile $teacher, bool $download = true): Response
    {
        abort_if($teacher->pendingStatement(), 409, 'Menunggu pernyataan Guru.');
        abort_unless(class_exists(Dompdf::class), 503, 'Generator PDF belum tersedia di server.');
        $signature = filled($teacher->signature_path) && Storage::disk('local')->exists($teacher->signature_path)
            ? $this->signatureDataUri($teacher->signature_path)
            : null;

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(view('public.teacher-availability.pdf', [
            'teacher' => $teacher,
            'signature' => $signature,
            'participationRole' => $this->participationRoleLabel($teacher->participation_role),
            'rombelLabels' => collect($teacher->rombels ?? [])
                ->map(fn (string $rombel) => TeacherProfile::ROMBELS[$rombel] ?? strtoupper($rombel))
                ->values(),
            'nightLabels' => collect($teacher->available_nights ?? [])
                ->sortBy(fn (string $night) => ($teacher->night_priorities ?? [])[$night] ?? 99)
                ->map(fn (string $night) => TeacherProfile::NIGHTS[$night] ?? $night)
                ->values(),
            'competencyLabels' => collect($teacher->competencies ?? [])
                ->map(fn (string $competency) => $this->competencyLabel($competency))
                ->values(),
            'materialReadiness' => match ($teacher->material_readiness) {
                'ready' => 'Bersedia',
                'needs_support' => 'Perlu pendampingan',
                default => '-',
            },
            'backupPreference' => match ($teacher->backup_contact_preference) {
                'ready' => 'Bersedia',
                'one_day_notice' => 'Bersedia apabila dikabari minimal satu hari sebelumnya',
                'unavailable' => 'Belum memungkinkan',
                default => '-',
            },
        ])->render(), 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $filename = 'surat-kesediaan-guru-'.str($teacher->name)->slug().'.pdf';

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($download ? 'attachment' : 'inline').'; filename="'.$filename.'"',
        ]);
    }

    private function decodeSignature(string $dataUrl): string
    {
        if (! preg_match('/^data:image\/png;base64,([A-Za-z0-9+\/=]+)$/', $dataUrl, $matches)) {
            throw ValidationException::withMessages([
                'signature' => 'Tanda tangan tidak valid. Silakan hapus lalu tanda tangani kembali.',
            ]);
        }

        $binary = base64_decode($matches[1], true);
        $imageInfo = $binary !== false ? @getimagesizefromstring($binary) : false;

        if ($binary === false || strlen($binary) > 1000000 || ! $imageInfo || ($imageInfo['mime'] ?? null) !== 'image/png') {
            throw ValidationException::withMessages([
                'signature' => 'Tanda tangan tidak valid atau terlalu besar.',
            ]);
        }

        return $binary;
    }

    private function signatureDataUri(string $path): string
    {
        return 'data:image/png;base64,'.base64_encode(Storage::disk('local')->get($path));
    }

    private function participationRoleLabel(string $role): string
    {
        return match ($role) {
            TeacherProfile::ROLE_BOTH => 'Siap menjadi pengajar utama dan cadangan',
            TeacherProfile::ROLE_MAIN => 'Siap menjadi pengajar utama',
            TeacherProfile::ROLE_BACKUP => 'Siap menjadi pengajar cadangan',
            TeacherProfile::ROLE_AS_NEEDED => 'Siap membantu sesuai kebutuhan',
            default => 'Saat ini belum memungkinkan',
        };
    }

    private function competencyLabel(string $competency): string
    {
        return match ($competency) {
            'quran' => "Makna Al-Qur'an",
            'hadith' => 'Makna Al-Hadits',
            'memorization' => 'Hafalan',
            'practice' => 'Praktik',
            'class_support' => 'Pendampingan dan pengondisian kelas',
            'all_materials' => 'Bersedia mempelajari seluruh materi',
            default => $competency,
        };
    }
}
