<?php

namespace App\Domain\Telegram;

use App\Domain\Telegram\Models\TelegramBot;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class HttpTelegramClient implements TelegramClient
{
    public function __construct(private readonly string $apiBase) {}

    public function sendMessage(TelegramBot $bot, int $chatId, string $text, array $inlineKeyboard = []): void
    {
        $this->call($bot, 'sendMessage', array_filter([
            'chat_id' => $chatId,
            'text' => $text,
            'reply_markup' => $inlineKeyboard ? ['inline_keyboard' => $inlineKeyboard] : null,
        ]));
    }

    public function answerCallback(TelegramBot $bot, string $callbackQueryId): void
    {
        $this->call($bot, 'answerCallbackQuery', ['callback_query_id' => $callbackQueryId]);
    }

    public function setWebhook(TelegramBot $bot, string $url): void
    {
        $this->call($bot, 'setWebhook', [
            'url' => $url,
            'secret_token' => $bot->webhook_secret,
            'allowed_updates' => ['message', 'callback_query'],
        ]);
    }

    /** @param array<string, mixed> $payload */
    private function call(TelegramBot $bot, string $method, array $payload): void
    {
        $response = Http::timeout(10)->asJson()->post("{$this->apiBase}/bot{$bot->token}/{$method}", $payload);

        if (! $response->successful() || $response->json('ok') !== true) {
            // The URL contains the bot token, so it is deliberately left out of the message.
            throw new RuntimeException("Telegram {$method} failed: ".($response->json('description') ?? 'HTTP '.$response->status()));
        }
    }
}
