<?php

namespace Tests\Feature;

use App\Models\SiswaKarakterChecklist;
use App\Models\TeacherSchedulePeriod;
use App\Notifications\BlockedWebPushChannel;
use App\Notifications\TaskBadgeWebPushNotification;
use App\Providers\ServiceLayerServiceProvider;
use App\Services\TaskPwaNotificationService;
use App\Services\TeacherSchedulePwaNotificationService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification as Notifications;
use NotificationChannels\WebPush\WebPushChannel;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\TestCase;

class StagingWebPushTest extends TestCase
{
    public static function stagingSignals(): array
    {
        return [
            ['staging', 'https://example.invalid'],
            ['production', 'https://STAGING.pkgenerus.my.id:443/app'],
        ];
    }

    #[DataProvider('stagingSignals')]
    public function test_staging_blocks_web_push_without_queries_or_delivery(string $env, string $url): void
    {
        Http::preventStrayRequests();
        Notifications::fake();
        Event::listen(QueryExecuted::class, fn () => $this->fail('Unexpected database query'));
        config([
            'app.env' => $env,
            'app.url' => $url,
            'webpush.vapid.public_key' => 'synthetic-public',
            'webpush.vapid.private_key' => 'synthetic-private',
            'webpush.enabled' => true,
            'fcm.enabled' => false,
        ]);
        // Reapply registration after changing the boot-time configuration.
        (new ServiceLayerServiceProvider($this->app))->register();
        $this->assertInstanceOf(BlockedWebPushChannel::class, app(WebPushChannel::class));
        $recipient = new stdClass;
        $this->assertSame([], (new TaskBadgeWebPushNotification('', '', '/', '', 0))->via($recipient));
        $this->assertFalse(Event::until(new NotificationSending($recipient, new Notification, WebPushChannel::class)));
        $this->assertNull(Event::until(new NotificationSending($recipient, new Notification, 'mail')));

        $tasks = app(TaskPwaNotificationService::class);
        $teachers = app(TeacherSchedulePwaNotificationService::class);
        $this->assertSame(0, $tasks->notifyStudentsWithPendingTasks());
        $this->assertSame(0, $tasks->notifyPamongAboutSubmission(new SiswaKarakterChecklist));
        $this->assertSame(0, $teachers->notifyDue());
        $this->assertSame(0, $teachers->notifyPublished(new TeacherSchedulePeriod));

        $this->assertSame(0, Artisan::call('staging:verify-webpush'));
        $this->assertSame('WEBPUSH_BLOCKED=YES', trim(Artisan::output()));
        Event::forget(NotificationSending::class);
        $this->assertSame(1, Artisan::call('staging:verify-webpush'));
        $this->assertSame('', Artisan::output());
        Notifications::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_production_keeps_web_push_and_fails_preflight(): void
    {
        config(['app.env' => 'production', 'app.url' => 'https://pkgenerus.my.id/staging']);
        $recipient = new stdClass;
        $notification = new TaskBadgeWebPushNotification('', '', '/', '', 0);
        $this->assertSame([WebPushChannel::class], $notification->via($recipient));
        $this->assertNull(Event::until(new NotificationSending($recipient, $notification, WebPushChannel::class)));
        $this->assertFalse(app()->bound(WebPushChannel::class));
        $this->assertSame(1, Artisan::call('staging:verify-webpush'));
        $this->assertSame('', Artisan::output());
    }
}
