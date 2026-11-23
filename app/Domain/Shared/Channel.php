<?php

namespace App\Domain\Shared;

/** Where a booking, payment or customer interaction originated. */
enum Channel: string
{
    case Web = 'web';
    case TelegramBot = 'telegram_bot';
    case TelegramMiniApp = 'telegram_mini_app';
    // Reserved for later releases; accepted by the schema, not yet produced by any interface.
    case MobileApp = 'mobile_app';
    case ExternalApi = 'external_api';
    case PhysicalPos = 'physical_pos';
}
