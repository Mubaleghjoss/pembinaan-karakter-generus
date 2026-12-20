<?php

namespace App\Support;

use Illuminate\Notifications\Events\NotificationSending;
use NotificationChannels\WebPush\WebPushChannel;

final class WebPushGuard
{
    public static function blocked(): bool
    {
        $host = strtolower((string) parse_url(trim((string) config('app.url')), PHP_URL_HOST));

        return app()->environment('staging')
            || strtolower(trim((string) config('app.env'))) === 'staging'
            || str_starts_with($host, 'staging.');
    }

    public static function cancel(NotificationSending $event): ?bool
    {
        // Explicit channels (including serialized jobs) can bypass via().
        if (self::blocked() && is_a($event->channel, WebPushChannel::class, true)) {
            return false;
        }

        return null;
    }
}
