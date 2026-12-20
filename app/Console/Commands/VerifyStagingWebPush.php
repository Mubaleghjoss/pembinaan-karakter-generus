<?php

namespace App\Console\Commands;

use App\Notifications\BlockedWebPushChannel;
use App\Notifications\TaskBadgeWebPushNotification;
use App\Support\WebPushGuard;
use Illuminate\Console\Command;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use NotificationChannels\WebPush\WebPushChannel;
use stdClass;
use Throwable;

final class VerifyStagingWebPush extends Command
{
    protected $signature = 'staging:verify-webpush';

    protected $description = 'Verify staging Web Push suppression without dispatching a notification';

    public function handle(): int
    {
        try {
            $recipient = new stdClass;
            $notification = new TaskBadgeWebPushNotification('', '', '/', '', 0);
            $event = new NotificationSending($recipient, $notification, WebPushChannel::class);

            if (! WebPushGuard::blocked()
                || $notification->via($recipient) !== []
                || Event::until($event) !== false
                || ! app()->bound(WebPushChannel::class)
                || ! (app(WebPushChannel::class) instanceof BlockedWebPushChannel)) {
                return self::FAILURE;
            }
        } catch (Throwable) {
            return self::FAILURE;
        }

        $this->line('WEBPUSH_BLOCKED=YES');

        return self::SUCCESS;
    }
}
