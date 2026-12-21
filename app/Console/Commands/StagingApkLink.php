<?php

namespace App\Console\Commands;

use App\Support\StagingApkLinks;
use Illuminate\Console\Command;

final class StagingApkLink extends Command
{
    protected $signature = 'staging:apk-link {--hours=48 : Masa berlaku tautan dalam jam (1–72)}';

    protected $description = 'Buat tautan sementara untuk penguji APK staging';

    public function handle(): int
    {
        if (! StagingApkLinks::available()) {
            $this->error('Perintah ini hanya tersedia pada server staging resmi.');

            return self::FAILURE;
        }

        $hours = (string) $this->option('hours');
        if (! preg_match('/^[1-9][0-9]?$/D', $hours) || (int) $hours > 72) {
            $this->error('Gunakan bilangan bulat antara 1 dan 72 jam.');

            return self::INVALID;
        }

        $link = StagingApkLinks::issue((int) $hours);
        if ($link === null) {
            $this->error('Periksa alamat staging dan status tautan APK di panel administrasi.');

            return self::FAILURE;
        }

        $this->line($link);

        return self::SUCCESS;
    }
}
