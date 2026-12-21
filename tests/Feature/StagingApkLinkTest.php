<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

final class StagingApkLinkTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://staging.pkgenerus.my.id';
    private string $sandbox;
    private string $apk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->freezeTime();
        $this->sandbox = storage_path('framework/testing/tester-'.bin2hex(random_bytes(8)));
        $this->app->useStoragePath($this->sandbox);
        $this->apk = storage_path('app/private/staging-testers/pkg-staging.apk');
        File::ensureDirectoryExists(dirname($this->apk));
        File::put($this->apk, 'tester-only');
        $public = storage_path('app/releases');
        File::ensureDirectoryExists($public);
        File::put($public.'/pkgenerus-9.9.9-999.apk', 'public');
        config(['app.env' => 'staging', 'app.url' => self::ORIGIN, 'app_download.dir' => $public]);
        URL::useOrigin(self::ORIGIN);
        URL::forceScheme('https');
    }

    protected function tearDown(): void
    {
        if (isset($this->sandbox)) {
            File::deleteDirectory($this->sandbox);
        }
        parent::tearDown();
    }

    public function test_only_instructions_without_a_valid_temporary_link(): void
    {
        $this->withHeader('User-Agent', 'Android');
        foreach ([self::ORIGIN.'/download_app', URL::signedRoute('public.download-app'),
            URL::temporarySignedRoute('public.download-app', now()->subMinute()),
            URL::temporarySignedRoute('public.download-app', now()->addHour()).'&abi=arm64-v8a',
        ] as $url) {
            $this->get($url)->assertOk()->assertSee('Uji coba PKGenerus Staging')
                ->assertDontSee('Unduh APK Staging')->assertDontSee('/download_app/apk')
                ->assertDontSee('9.9.9')->assertHeader('Referrer-Policy', 'no-referrer');
        }
    }

    public function test_apk_requires_its_own_expiring_signature_even_for_head(): void
    {
        $page = URL::temporarySignedRoute('public.download-app', now()->addHour());
        foreach ([self::ORIGIN.'/download_app/apk', URL::signedRoute('public.download-app.apk'),
            str_replace('/download_app?', '/download_app/apk?', $page),
            URL::temporarySignedRoute('public.download-app.apk', now()->addHour()).'&extra=1',
        ] as $url) {
            $this->get($url)->assertForbidden();
            $this->head($url)->assertForbidden();
        }
    }

    public function test_command_page_and_private_apk_share_the_original_deadline(): void
    {
        $this->app->instance('env', 'staging');
        $this->assertSame(0, Artisan::call('staging:apk-link'));
        $page = trim(Artisan::output());
        $this->app->instance('env', 'testing');
        $deadline = now()->addHours(48);
        $this->assertSame(URL::temporarySignedRoute('public.download-app', $deadline), $page);
        $this->travel(47)->hours();
        $url = URL::temporarySignedRoute('public.download-app.apk', $deadline);
        $response = $this->withHeader('User-Agent', 'Android')->get($page)->assertOk()
            ->assertSee('Unduh APK Staging')->assertSee($url)->assertDontSee('9.9.9');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $download = $this->get($url)->assertOk()->assertDownload('pkg-staging.apk')
            ->assertHeader('Content-Type', 'application/vnd.android.package-archive');
        $this->assertSame(realpath($this->apk), $download->baseResponse->getFile()->getRealPath());
        $this->assertTrue($download->headers->hasCacheControlDirective('private'));
        $this->travelTo($deadline->copy()->addSecond());
        $this->get($url)->assertForbidden();
        $this->get($page)->assertOk()->assertDontSee('Unduh APK Staging');
    }

    public function test_missing_tester_apk_never_falls_back_to_public_release(): void
    {
        File::delete($this->apk);
        $this->get(URL::temporarySignedRoute('public.download-app', now()->addHour()))
            ->assertOk()->assertSee('Berkas uji belum tersedia')->assertDontSee('9.9.9');
        $this->get(URL::temporarySignedRoute('public.download-app.apk', now()->addHour()))->assertNotFound();
    }

    public function test_staging_rejects_wrong_origin_and_never_issues_links_in_production(): void
    {
        $this->get('https://example.org/download_app')->assertNotFound();
        $this->get('http://staging.pkgenerus.my.id/download_app/apk')->assertNotFound();
        $this->app->instance('env', 'staging');
        foreach (['0', '-1', '1.5', '73'] as $hours) {
            $this->assertSame(2, Artisan::call('staging:apk-link', ['--hours' => $hours]));
        }
        $this->assertSame(0, Artisan::call('staging:apk-link', ['--hours' => '72']));
        $this->assertSame(URL::temporarySignedRoute('public.download-app', now()->addHours(72)), trim(Artisan::output()));
        URL::useOrigin(self::ORIGIN.'.example.org');
        $this->assertSame(1, Artisan::call('staging:apk-link'));
        $this->assertStringNotContainsString('signature=', Artisan::output());
        URL::useOrigin(self::ORIGIN);
        config(['app.url' => self::ORIGIN.'.example.org']);
        $this->assertSame(1, Artisan::call('staging:apk-link'));
        config(['app.url' => self::ORIGIN, 'app.env' => 'production']);
        $this->app->instance('env', 'production');
        $this->assertSame(1, Artisan::call('staging:apk-link'));
    }
}
