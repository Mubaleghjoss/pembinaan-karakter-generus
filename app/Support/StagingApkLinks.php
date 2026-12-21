<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

final class StagingApkLinks
{
    public const ORIGIN = 'https://staging.pkgenerus.my.id';
    public const DISABLED = 'disabled';
    public const LEGACY = 'legacy';

    public static function available(?Request $request = null): bool
    {
        return app()->environment('staging') && config('app.env') === 'staging'
            && rtrim((string) config('app.url'), '/') === self::ORIGIN
            && ($request === null || $request->root() === self::ORIGIN);
    }

    // Keep an independent tombstone so losing the whole generation directory
    // cannot silently reactivate previously revoked unversioned links.
    private const MARKER = '.staging-apk-rotated';

    private static function directory(): string
    {
        return storage_path('app/private/staging-apk-links');
    }

    public static function generation(): ?string
    {
        $dir = self::directory();
        $entries = @scandir(dirname($dir));
        if ($entries === false) {
            return null;
        }
        if (! in_array(basename($dir), $entries, true)) {
            return in_array(self::MARKER, $entries, true) ? null : self::LEGACY;
        }

        $file = $dir.'/generation';
        if (is_link($dir) || is_link($file) || ! is_file($file)) {
            return null;
        }
        $state = @file_get_contents($file, false, null, 0, 65);

        return $state === self::DISABLED || (is_string($state) && preg_match('/^[a-f0-9]{64}$/D', $state))
            ? $state : null;
    }

    public static function rotate(bool $disable): bool
    {
        $dir = self::directory();
        if ((! is_dir($dir) && ! @mkdir($dir, 0700)) || is_link($dir)) {
            return false;
        }
        $marker = dirname($dir).'/'.self::MARKER;
        if (is_link($marker) || (! is_file($marker) && ! @touch($marker))) {
            return false;
        }
        $state = $disable ? self::DISABLED : bin2hex(random_bytes(32));
        $tmp = $dir.'/'.bin2hex(random_bytes(16));
        if (@file_put_contents($tmp, $state) !== strlen($state) || ! @rename($tmp, $dir.'/generation')) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    public static function active(?string $generation): bool
    {
        return $generation !== null && $generation !== self::DISABLED;
    }

    public static function parameters(string $generation): array
    {
        return $generation === self::LEGACY ? [] : ['generation' => $generation];
    }

    public static function issue(int $hours): ?string
    {
        if (! self::available() || $hours < 1 || $hours > 72) {
            return null;
        }
        $generation = self::generation();
        if (! self::active($generation)) {
            return null;
        }
        $url = URL::temporarySignedRoute('public.download-app', now()->addHours($hours), self::parameters($generation));

        return str_starts_with($url, self::ORIGIN.'/download_app?') ? $url : null;
    }
}
