<?php

namespace App\Domain\Notifications\Channels;

use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Notifications\NotificationChannel;
use App\Domain\Telegram\Models\TelegramBot;
use App\Domain\Telegram\Models\TelegramStaffLink;
use App\Domain\Telegram\TelegramClient;
use App\Domain\Tenancy\Models\Customer;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

/** Performs the actual send for one delivery. Throwing means "retry later". */
class ChannelSender
{
    public function __construct(private readonly TelegramClient $telegram, private readonly SmsSender $sms) {}

    public function send(NotificationDelivery $delivery): void
    {
        $recipient = $delivery->recipient_type === 'customer'
            ? Customer::where('organization_id', $delivery->organization_id)->find($delivery->recipient_id)
            : User::find($delivery->recipient_id);
        if (! $recipient) {
            throw new RuntimeException('Recipient no longer exists.');
        }

        match ($delivery->channel) {
            NotificationChannel::Telegram => $this->viaTelegram($delivery, $recipient),
            NotificationChannel::Email => Mail::raw($delivery->body, fn ($m) => $m->to($recipient->email)->subject($delivery->subject ?? '')),
            NotificationChannel::Sms => $this->sms->send($recipient->phone, $delivery->body),
            NotificationChannel::Web => null, // the delivery row itself is the in-app notification
        };
    }

    private function viaTelegram(NotificationDelivery $delivery, Customer|User $recipient): void
    {
        if ($recipient instanceof Customer) {
            if ($recipient->telegram_revoked_at !== null) {
                return; // unlinked since the notification was queued
            }
            [$botId, $chatId] = [$recipient->telegram_bot_id, $recipient->telegram_user_id];
        } else {
            $link = TelegramStaffLink::where('organization_id', $delivery->organization_id)->whereNull('revoked_at')
                ->whereHas('membership', fn ($q) => $q->where('user_id', $recipient->id)->where('is_active', true))->first();
            if (! $link) {
                return;
            }
            [$botId, $chatId] = [$link->telegram_bot_id, $link->telegram_user_id];
        }

        $bot = TelegramBot::where('is_active', true)->find($botId) ?? throw new RuntimeException('Telegram bot is not available.');
        $this->telegram->sendMessage($bot, (int) $chatId, $delivery->body, $delivery->keyboard ?? []);
    }
}
