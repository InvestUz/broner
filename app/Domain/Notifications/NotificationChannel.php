<?php

namespace App\Domain\Notifications;

enum NotificationChannel: string
{
    case Telegram = 'telegram';
    case Email = 'email';
    case Sms = 'sms';
    case Web = 'web';

    /** Used when a tenant has no explicit setting. SMS costs money, so it is opt-in. */
    public function enabledByDefault(): bool
    {
        return $this !== self::Sms;
    }
}
