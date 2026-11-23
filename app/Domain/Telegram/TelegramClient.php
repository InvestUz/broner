<?php

namespace App\Domain\Telegram;

use App\Domain\Telegram\Models\TelegramBot;

interface TelegramClient
{
    /**
     * @param  list<list<array{text: string, callback_data?: string, url?: string}>>  $inlineKeyboard
     *
     * @throws \RuntimeException when Telegram rejects the message or cannot be reached
     */
    public function sendMessage(TelegramBot $bot, int $chatId, string $text, array $inlineKeyboard = []): void;

    public function answerCallback(TelegramBot $bot, string $callbackQueryId): void;

    /**
     * Point the bot's updates at this application, authenticated by the bot's webhook secret.
     *
     * @throws \RuntimeException when Telegram rejects the request or cannot be reached
     */
    public function setWebhook(TelegramBot $bot, string $url): void;
}
