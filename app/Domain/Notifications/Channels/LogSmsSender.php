<?php

namespace App\Domain\Notifications\Channels;

use Illuminate\Support\Facades\Log;

class LogSmsSender implements SmsSender
{
    public function send(string $phone, string $text): void
    {
        Log::info('sms.not_sent_no_provider', ['phone_suffix' => substr($phone, -4), 'length' => mb_strlen($text)]);
    }
}
