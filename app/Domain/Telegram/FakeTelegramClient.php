<?php

namespace App\Domain\Telegram;

use App\Domain\Telegram\Models\TelegramBot;

/** Records outgoing messages instead of sending them. Used by automated tests. */
class FakeTelegramClient implements TelegramClient
{
    /** @var list<array{bot: int, chat: int, text: string, keyboard: array}> */
    public array $sent = [];

    /** @var list<array{bot: int, url: string, secret: string}> */
    public array $webhooks = [];

    public function sendMessage(TelegramBot $bot, int $chatId, string $text, array $inlineKeyboard = []): void
    {
        $this->sent[] = ['bot' => $bot->id, 'chat' => $chatId, 'text' => $text, 'keyboard' => $inlineKeyboard];
    }

    public function answerCallback(TelegramBot $bot, string $callbackQueryId): void {}

    public function setWebhook(TelegramBot $bot, string $url): void
    {
        $this->webhooks[] = ['bot' => $bot->id, 'url' => $url, 'secret' => $bot->webhook_secret];
    }

    /** @return array{bot: int, chat: int, text: string, keyboard: array}|null */
    public function last(?int $chatId = null): ?array
    {
        $messages = $chatId === null ? $this->sent : array_values(array_filter($this->sent, fn ($m) => $m['chat'] === $chatId));

        return $messages ? end($messages) : null;
    }

    /** All button payloads (callback_data or url) of the last message to a chat. */
    public function lastButtons(int $chatId): array
    {
        $buttons = [];
        foreach ($this->last($chatId)['keyboard'] ?? [] as $row) {
            foreach ($row as $button) {
                $buttons[] = $button['callback_data'] ?? $button['url'];
            }
        }

        return $buttons;
    }
}
