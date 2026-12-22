<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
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

    private function signIn(string $role = User::ROLE_ADMIN): void
    {
        $record = Role::firstOrCreate(['name' => $role], ['display_name' => $role, 'description' => $role]);
        $this->actingAs(User::factory()->create(['role_id' => $record->id, 'status' => 'active']));
        $this->app->instance('env', 'staging');
        $this->withSession(['_token' => 'panel-test'])->withHeader('X-CSRF-TOKEN', 'panel-test');
    }

    public function test_panel_requires_admin_official_staging_and_csrf(): void
    {
        $panel = route('admin.staging-apk');
        $this->getJson($panel)->assertUnauthorized();
        $this->signIn(User::ROLE_TEACHER);
        $this->postJson($panel, ['action' => 'disable'])->assertForbidden();
        $this->signIn();
        $this->get('https://example.org/admin/staging-apk')->assertNotFound();
        $this->get($panel)->assertOk()->assertSee('Data Kesediaan Guru')->assertSee('#akun-guru')
            ->assertSee('pkg-staging.apk')->assertDontSee('signature=');
        $this->withHeader('X-CSRF-TOKEN', 'wrong')->post($panel, ['action' => 'disable'])->assertStatus(419);
        $this->app->instance('env', 'production');
        $this->get($panel)->assertNotFound();
    }

    public function test_panel_validates_duration_file_and_rate_limit(): void
    {
        $this->signIn();
        $panel = route('admin.staging-apk');
        foreach ([0, 73, '1.5'] as $hours) {
            $this->postJson($panel, compact('hours') + ['action' => 'create'])->assertUnprocessable();
        }
        File::delete($this->apk);
        $this->post($panel, ['action' => 'create', 'hours' => 1])->assertStatus(409)->assertDontSee('signature=');
        for ($i = 0; $i < 8; $i++) {
            $this->get($panel)->assertOk();
        }
        $this->post($panel, ['action' => 'disable'])->assertStatus(429);
    }

    public function test_reopen_and_check_tester_page_without_renewing_or_exposing_revoked_links(): void
    {
        $this->signIn();
        $panel = route('admin.staging-apk');
        $url = $this->post($panel, ['action' => 'create', 'hours' => 1])->assertOk()
            ->assertSee('Aktif sampai')->assertSee('WIB')->viewData('link');
        $this->travel(1)->minute();
        $this->get($panel)->assertOk()->assertSee($url)->assertViewHas('link', $url);
        $check = fn ($v) => $this->post($panel, ['action' => 'check', 'tester_url' => $v])->assertOk();
        $check($url)->assertSee('Tautan valid. APK tersedia.');
        $check($url.'0')->assertSee('Tautan tidak valid')->assertViewHas('link', null);
        $check('https://example.org/download_app?x=1')->assertSee('Tautan tidak valid');
        $this->post($panel, ['action' => 'rotate'])->assertOk();
        $this->get($panel)->assertDontSee($url);
        $check($url)->assertSee('Tautan tidak valid');
        $new = $this->post($panel, ['action' => 'create', 'hours' => 1])->assertOk()->viewData('link');
        $check($new)->assertSee('Tautan valid. APK tersedia.');
        $this->travel(61)->minutes();
        $this->get($panel)->assertDontSee($new);
        $check($new)->assertSee('Tautan tidak valid');
    }

    public function test_rotation_and_disable_cover_cli_page_and_direct_download(): void
    {
        $this->signIn();
        $panel = route('admin.staging-apk');
        $legacy = URL::temporarySignedRoute('public.download-app', now()->addHour());
        $legacyApk = URL::temporarySignedRoute('public.download-app.apk', now()->addHour());
        $created = $this->post($panel, ['action' => 'create', 'hours' => 1])->assertOk()
            ->assertSee($legacy)->assertSee('Salin tautan')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertTrue($created->headers->hasCacheControlDirective('no-store'));
        $this->post($panel, ['action' => 'rotate'])->assertOk();
        $this->get($legacy)->assertDontSee('Unduh APK Staging');
        $this->head($legacyApk)->assertForbidden();
        $this->assertSame(0, Artisan::call('staging:apk-link', ['--hours' => 72]));
        $page = trim(Artisan::output());
        $this->post($panel, ['action' => 'create', 'hours' => 72])->assertOk()->assertSee($page);
        $apk = $this->get($page)->assertOk()->viewData('apkUrl');
        $this->get($apk)->assertDownload('pkg-staging.apk');
        $this->post($panel, ['action' => 'disable'])->assertOk();
        $this->assertSame(1, Artisan::call('staging:apk-link'));
        $this->post($panel, ['action' => 'create', 'hours' => 1])->assertStatus(409);
        $this->get($apk)->assertForbidden();
        $this->post($panel, ['action' => 'rotate'])->assertOk();
        $this->get($page)->assertDontSee('Unduh APK Staging');
        $this->get($apk)->assertForbidden();
        $this->get($legacyApk)->assertForbidden();
        $state = storage_path('app/private/staging-apk-links/generation');
        File::put($state, 'invalid');
        $this->assertSame(1, Artisan::call('staging:apk-link'));
        File::delete($state);
        $this->get($legacyApk)->assertForbidden();
        $this->assertSame(1, Artisan::call('staging:apk-link'));
        File::deleteDirectory(dirname($state));
        $this->get($legacyApk)->assertForbidden();
        $this->assertSame(1, Artisan::call('staging:apk-link'));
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
