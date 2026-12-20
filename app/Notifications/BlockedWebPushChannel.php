<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;

/** Backstop for direct channel resolution outside Laravel's notification events. */
final class BlockedWebPushChannel extends WebPushChannel
{
    // Never construct the transport or load VAPID credentials.
    public function __construct() {}

    public function send(mixed $notifiable, Notification $notification): void {}
}
