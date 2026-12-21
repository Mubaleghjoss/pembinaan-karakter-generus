<?php

namespace App\Console\Commands;

use App\Http\Controllers\AppDownloadController;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\URL;

final class StagingApkLink extends Command
{
    protected $signature = 'staging:apk-link {--hours=48 : Masa berlaku tautan dalam jam (1–72)}';

    protected $description = 'Buat tautan sementara untuk penguji APK staging';

    public function handle(): int
    {
        $origin = AppDownloadController::STAGING_ORIGIN;
        if (! app()->environment('staging') || config('app.env') !== 'staging'
            || rtrim((string) config('app.url'), '/') !== $origin) {
            $this->error('Perintah ini hanya tersedia pada server staging resmi.');

            return self::FAILURE;
        }

        $hours = (string) $this->option('hours');
        if (! preg_match('/^[1-9][0-9]?$/D', $hours) || (int) $hours > 72) {
            $this->error('Gunakan bilangan bulat antara 1 dan 72 jam.');

            return self::INVALID;
        }

        $link = URL::temporarySignedRoute('public.download-app', now()->addHours((int) $hours));
        if (! str_starts_with($link, $origin.'/download_app?')) {
            $this->error('Alamat tautan tidak sesuai dengan alamat staging.');

            return self::FAILURE;
        }

        $this->line($link);

        return self::SUCCESS;
    }
}
