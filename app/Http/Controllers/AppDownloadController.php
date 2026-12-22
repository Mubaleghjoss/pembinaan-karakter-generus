<?php

namespace App\Http\Controllers;

use App\Models\ThemeSetting;
use App\Support\StagingApkLinks;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Distribusi APK PKGenerus: halaman /download_app dan berkas /download_app/apk.
 *
 * Catatan penting soal "popup install langsung muncul di HP":
 * Android TIDAK mengizinkan situs web memunculkan dialog install begitu saja.
 * Yang terjadi (dan yang di-optimalkan di sini) adalah:
 *   1. Browser mengunduh berkas .apk sampai selesai.
 *   2. Karena Content-Type = application/vnd.android.package-archive, Android
 *      mengenali berkas sebagai paket aplikasi lalu menampilkan notifikasi /
 *      tombol "Buka" yang membuka Package Installer -> POPUP INSTALL.
 * Syarat mutlak: header Content-Type & Content-Length benar, koneksi HTTPS,
 * dan pengguna sudah mengizinkan "Install unknown apps" untuk browsernya.
 */
class AppDownloadController extends Controller
{
    public const STAGING_ORIGIN = StagingApkLinks::ORIGIN;

    private const TESTER_HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    private function stagingRequest(Request $request): bool
    {
        $origin = rtrim((string) config('app.url'), '/');
        $staging = config('app.env') === 'staging';
        if (! $staging && ! (app()->bound('env') && app('env') === 'staging')
            && strtolower((string) parse_url($origin, PHP_URL_HOST)) !== 'staging.pkgenerus.my.id'
            && $request->getHost() !== 'staging.pkgenerus.my.id') {
            return false;
        }

        // Jangan pernah kembali ke rilis publik bila konfigurasi staging tidak cocok.
        abort_unless($staging && app()->environment('staging', 'testing') && $origin === self::STAGING_ORIGIN
            && $request->root() === self::STAGING_ORIGIN, 404);

        return true;
    }

    private function testerExpiry(Request $request): ?int
    {
        $expires = $request->query->all()['expires'] ?? null;
        if (! is_string($expires) || ! ctype_digit($expires) || (int) $expires <= now()->timestamp
            || ! is_string($request->query->all()['signature'] ?? null)
            || ! $request->hasValidSignature()) {
            return null;
        }

        $generation = StagingApkLinks::generation();
        if (! StagingApkLinks::active($generation)
            || ($request->query->all()['generation'] ?? null) !== (StagingApkLinks::parameters($generation)['generation'] ?? null)) {
            return null;
        }

        return (int) $expires;
    }

    private function testerApk(): ?string
    {
        $dir = storage_path('app/private/staging-testers');
        $path = $dir.'/pkg-staging.apk';

        return ! is_link($dir) && ! is_link($path) && is_file($path)
            && is_readable($path) && filesize($path) > 0 ? $path : null;
    }

    private function testerPage(Request $request): Response
    {
        $expires = $this->testerExpiry($request);
        $apkUrl = null;
        if ($expires !== null && $this->testerApk() !== null) {
            // Laravel menafsirkan integer sebagai durasi, bukan waktu Unix.
            // Carry only the validated page generation, never upgrade an old page during rotation.
            $apkUrl = URL::temporarySignedRoute('public.download-app.apk', Carbon::createFromTimestamp($expires),
                $request->query->has('generation') ? ['generation' => $request->query('generation')] : []);
            abort_unless(str_starts_with($apkUrl, self::STAGING_ORIGIN.'/download_app/apk?'), 404);
        }

        return response()->view('public.download-app-staging', [
            'theme' => ThemeSetting::current(),
            'authorized' => $expires !== null,
            'apkUrl' => $apkUrl,
        ], 200, self::TESTER_HEADERS);
    }

    public function panel(Request $request): Response
    {
        abort_unless(StagingApkLinks::available($request), 404);
        $link = null;
        $notice = null;
        $hours = 48;
        $status = 200;
        $expiresAt = null;
        $key = 'tester_link_'.auth('web')->id();
        $generation = StagingApkLinks::generation();
        $saved = $request->session()->get($key);
        if ($request->isMethod('get') && is_array($saved)) {
            if (StagingApkLinks::active($generation) && $saved['generation'] === $generation
                && $saved['expires'] > now()->timestamp && $this->testerApk() !== null) {
                $expiresAt = Carbon::createFromTimestamp($saved['expires']);
                $link = URL::temporarySignedRoute('public.download-app', $expiresAt, StagingApkLinks::parameters($generation));
                $notice = 'Tautan terakhir yang dibuat di sesi ini masih aktif.';
            } else {
                $request->session()->forget($key);
                $notice = 'Tautan terakhir kedaluwarsa, dicabut, atau APK tidak tersedia.';
            }
        }
        if ($request->isMethod('post')) {
            $action = $request->validate(['action' => 'required|string|in:create,check,disable,rotate'])['action'];
            if ($action === 'check') {
                // Validate locally using the same policy as the download page. Never fetch a supplied URL.
                $input = $request->post('tester_url');
                $candidate = is_string($input) ? trim($input) : '';
                $notice = 'Tautan tidak valid, kedaluwarsa, atau sudah dicabut.';
                if (strlen($candidate) <= 512 && str_starts_with($candidate, self::STAGING_ORIGIN.'/download_app?')
                    && preg_match('/\A[a-zA-Z0-9.:\/?&=_-]+\z/D', $candidate)) {
                    $until = $this->testerExpiry(Request::create($candidate, 'GET'));
                    if ($until !== null) {
                        if ($this->testerApk() !== null) {
                            $link = $candidate;
                            $expiresAt = Carbon::createFromTimestamp($until);
                            $notice = 'Tautan valid. APK tersedia.';
                        } else {
                            $notice = 'Tautan valid, tetapi APK belum tersedia.';
                        }
                    }
                }
            } elseif ($action === 'create') {
                $hours = (int) $request->validate(['hours' => 'required|integer|between:1,72'])['hours'];
                if ($this->testerApk() === null) {
                    $status = 409;
                } elseif (($link = StagingApkLinks::issue($hours)) === null) {
                    $notice = 'Tautan tidak dapat dibuat. Periksa status dan alamat staging.';
                    $status = 409;
                } else {
                    $until = $this->testerExpiry(Request::create($link, 'GET'));
                    abort_if($until === null, 409);
                    $expiresAt = Carbon::createFromTimestamp($until);
                    $request->session()->put($key, ['generation' => $generation, 'expires' => $until]);
                    $notice = 'Tautan berhasil dibuat. Tekan Salin tautan untuk membagikannya.';
                }
            } elseif (! StagingApkLinks::rotate($action === 'disable')) {
                $notice = 'Perubahan gagal disimpan. Jangan anggap tautan lama sudah dicabut.';
                $status = 503;
            } else {
                $request->session()->forget($key);
                $notice = 'Semua tautan lama telah dicabut.';
            }
        }

        $generation = StagingApkLinks::generation();
        $path = $this->testerApk();

        return response()->view('admin.staging-apk', [
            'size' => $path ? filesize($path) : null,
            'active' => StagingApkLinks::active($generation),
            'stateError' => $generation === null,
            'link' => $link,
            'expiresAt' => $expiresAt?->setTimezone('Asia/Jakarta')->locale('id')->isoFormat('D MMMM YYYY, HH:mm:ss'),
            'hours' => $hours,
            'notice' => $notice,
        ], $status, self::TESTER_HEADERS);
    }

    /** Halaman informasi + tombol unduh. */
    public function page(Request $request)
    {
        if ($this->stagingRequest($request)) {
            return $this->testerPage($request);
        }

        $release = $this->latestRelease();
        $isAndroid = $this->isAndroid($request);

        // Di Android, unduhan dimulai otomatis supaya notifikasi "Buka"
        // (pemicu popup install) muncul tanpa langkah tambahan.
        $autoStart = $isAndroid
            && (bool) config('app_download.auto_start', true)
            && $release !== null
            && ! $request->boolean('no_auto');

        return response()
            ->view('public.download-app', [
                'theme' => ThemeSetting::current(),
                'release' => $release,
                'isAndroid' => $isAndroid,
                'autoStart' => $autoStart,
                'minAndroid' => config('app_download.min_android', '7.0'),
                'isSecure' => $request->isSecure(),
            ])
            // Halaman versi tidak boleh di-cache proxy: user harus lihat rilis terbaru.
            ->header('Cache-Control', 'no-store, max-age=0');
    }

    /** Kirim berkas APK dengan header yang membuat Android menawarkan install. */
    public function apk(Request $request): BinaryFileResponse|StreamedResponse|Response
    {
        if ($this->stagingRequest($request)) {
            abort_if($this->testerExpiry($request) === null, 403);
            $path = $this->testerApk();
            abort_if($path === null, 404);

            return response()->download($path, 'pkg-staging.apk', self::TESTER_HEADERS + [
                'Content-Type' => 'application/vnd.android.package-archive',
                'Content-Length' => (string) filesize($path),
            ])->setPrivate();
        }

        $release = $this->latestRelease($request->query->all()['abi'] ?? null);

        if ($release === null) {
            return response()->view('public.download-app-missing', [
                'theme' => ThemeSetting::current(),
            ], 404);
        }

        $downloadName = str_replace(
            '{version}',
            $release['version_name'].'-'.$release['version_code'],
            basename((string) config('app_download.filename', 'pkgenerus-{version}.apk'))
        );
        // Nama dari konfigurasi masuk ke Content-Disposition. Batasi ke nama
        // ASCII aman agar separator path/control character tidak ikut ke header.
        $downloadName = preg_replace('/[^A-Za-z0-9._-]+/', '-', $downloadName) ?: 'pkgenerus.apk';
        if (! str_ends_with(strtolower($downloadName), '.apk')) {
            $downloadName .= '.apk';
        }

        return response()->download($release['path'], $downloadName, [
            // WAJIB: tanpa MIME ini Android menyimpan berkas sebagai file biasa
            // dan tidak menawarkan install.
            'Content-Type' => 'application/vnd.android.package-archive',
            // WAJIB: tanpa Content-Length, progres unduhan tidak diketahui dan
            // sebagian Download Manager menolak menawarkan install.
            'Content-Length' => (string) $release['size'],
            'Cache-Control' => 'no-store, max-age=0',
            'X-Apk-Sha256' => $release['sha256'],
            'X-Apk-Abi' => $release['abi'],
        ]);
    }

    /**
     * Metadata rilis terbaru, atau null bila belum ada APK yang diunggah.
     *
     * @return array{path:string,file:string,abi:string,version_name:string,version_code:string,size:int,sha256:string,released_at:Carbon,notes:array<int,string>}|null
     */
    protected function latestRelease(mixed $preferred = null): ?array
    {
        $dir = (string) config('app_download.dir');

        if ($dir === '' || ! is_dir($dir)) {
            return null;
        }

        $realDir = realpath($dir);
        if ($realDir === false) {
            return null;
        }

        $files = array_values(array_filter(
            glob($realDir.DIRECTORY_SEPARATOR.'*.apk') ?: [],
            static function (string $file) use ($realDir): bool {
                $realFile = realpath($file);

                // Jangan layani direktori, file tak terbaca, atau symlink yang
                // lolos dari direktori rilis yang dikonfigurasi.
                return $realFile !== false
                    && ! is_link($file)
                    && preg_match('/^pkgenerus-\d+\.\d+(?:\.\d+)?[-_][1-9]\d*\.apk$/D', basename($file)) === 1
                    && is_file($realFile)
                    && filesize($realFile) > 0
                    && is_readable($realFile)
                    && str_starts_with($realFile, $realDir.DIRECTORY_SEPARATOR);
            }
        ));

        if ($files === []) {
            return null;
        }

        // Only root universal files commit a release. Never choose a newer orphan split.
        usort($files, function (string $a, string $b) {
            $va = $this->versionFromFilename($a);
            $vb = $this->versionFromFilename($b);

            if ($va['version_code'] !== $vb['version_code']) {
                return (int) $vb['version_code'] <=> (int) $va['version_code'];
            }

            return filemtime($b) <=> filemtime($a);
        });

        $path = $files[0];
        $meta = $this->versionFromFilename($path);
        $notes = $this->notesFor(basename($path), $dir);
        $abi = 'universal';
        $hash = null;
        if (in_array($preferred, ['arm64-v8a', 'armeabi-v7a'], true)) {
            $variantDir = $realDir.DIRECTORY_SEPARATOR.$preferred;
            $candidate = $variantDir.DIRECTORY_SEPARATOR.basename($path);
            $digest = $candidate.'.sha256';
            if (realpath($variantDir) === $variantDir && ! is_link($variantDir)
                && realpath($candidate) === $candidate && ! is_link($candidate)
                && realpath($digest) === $digest && ! is_link($digest)
                && is_file($candidate) && is_readable($candidate) && filesize($candidate) > 0
                && is_file($digest) && is_readable($digest) && filesize($digest) <= 66) {
                $expected = trim((string) file_get_contents($digest));
                $actual = hash_file('sha256', $candidate);
                if ($actual !== false && hash_equals($actual, $expected)) {
                    $abi = $preferred;
                    $path = $candidate;
                    $hash = $actual;
                }
            }
        }
        $hash ??= hash_file('sha256', $path);
        if ($hash === false) {
            return null;
        }

        return [
            'abi' => $abi,
            'path' => $path,
            'file' => basename($path),
            'version_name' => $meta['version_name'],
            'version_code' => $meta['version_code'],
            'size' => (int) filesize($path),
            'sha256' => $hash,
            'released_at' => Carbon::createFromTimestamp(filemtime($path)),
            'notes' => $notes,
        ];
    }

    /** Ambil versi dari nama berkas: pkgenerus-1.4.0-14.apk -> 1.4.0 / 14. */
    protected function versionFromFilename(string $path): array
    {
        $base = basename($path, '.apk');

        if (preg_match('/(\d+\.\d+(?:\.\d+)?)(?:[-_](\d+))?$/', $base, $m) === 1) {
            return [
                'version_name' => $m[1],
                'version_code' => $m[2] ?? '0',
            ];
        }

        return ['version_name' => $base, 'version_code' => '0'];
    }

    /**
     * Changelog opsional dari releases.json:
     *   { "pkgenerus-1.4.0-14.apk": ["Perbaikan tombol kembali", "..."] }
     *
     * @return array<int,string>
     */
    protected function notesFor(string $file, string $dir): array
    {
        $json = rtrim($dir, '/\\').DIRECTORY_SEPARATOR.'releases.json';

        if (! is_file($json)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($json), true);

        if (! is_array($data) || ! isset($data[$file]) || ! is_array($data[$file])) {
            return [];
        }

        return array_values(array_map('strval', $data[$file]));
    }

    protected function isAndroid(Request $request): bool
    {
        return str_contains(strtolower((string) $request->userAgent()), 'android');
    }
}
