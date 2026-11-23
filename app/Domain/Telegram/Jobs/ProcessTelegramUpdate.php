<?php

namespace App\Domain\Telegram\Jobs;

use App\Domain\Telegram\BotUpdateHandler;
use App\Domain\Telegram\Models\TelegramBot;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** The webhook endpoint only authenticates and enqueues; all work happens here. */
class ProcessTelegramUpdate implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 5;

    /** @param array<string, mixed> $update */
    public function __construct(public readonly int $botId, public readonly array $update) {}

    public function handle(BotUpdateHandler $handler): void
    {
        if ($bot = TelegramBot::where('is_active', true)->find($this->botId)) {
            $handler->handle($bot, $this->update);
        }
    }
}
