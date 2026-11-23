<?php

namespace App\Domain\Notifications\Channels;

/** SMS provider boundary. No SMS provider has been chosen; LogSmsSender is bound until one is. */
interface SmsSender
{
    public function send(string $phone, string $text): void;
}
