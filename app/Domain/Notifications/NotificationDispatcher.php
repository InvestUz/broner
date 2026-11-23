<?php

namespace App\Domain\Notifications;

use App\Domain\Notifications\Jobs\SendNotificationDelivery;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Notifications\Models\NotificationSetting;
use App\Domain\Notifications\Models\NotificationTemplate;
use App\Domain\Telegram\Models\TelegramStaffLink;
use App\Domain\Tenancy\Models\Customer;
use App\Domain\Tenancy\Models\Organization;
use App\Models\User;

/**
 * The one way anything in the system notifies a person.
 *
 * For each channel that the tenant has enabled and on which the recipient is
 * reachable, a delivery row is written and a queued job sends it. The row's
 * idempotency key is unique, so handling the same domain event twice (a
 * replayed webhook, a retried job) cannot notify anyone twice.
 */
class NotificationDispatcher
{
    /**
     * @param  array<string, string|int>  $data  template placeholders
     * @param  string  $subjectKey  what this notification is about, e.g. "booking:42"; part of the idempotency key
     * @param  list<list<array{text: string, callback_data: string}>>  $telegramKeyboard  inline buttons, Telegram channel only
     * @return int number of deliveries queued
     */
    public function notify(Organization $org, NotificationEvent $event, Customer|User $recipient, array $data, string $subjectKey, array $telegramKeyboard = []): int
    {
        $recipientType = $recipient instanceof Customer ? 'customer' : 'user';
        $locale = $this->localeFor($org, $recipient);
        $settings = NotificationSetting::where('organization_id', $org->id)->where('event', $event->value)->pluck('enabled', 'channel');
        $queued = 0;

        foreach (NotificationChannel::cases() as $channel) {
            if (! ($settings[$channel->value] ?? $channel->enabledByDefault()) || ! $this->reachable($org, $recipient, $channel)) {
                continue;
            }
            [$subject, $body] = $this->render($org, $event, $channel, $locale, $data);

            $key = hash('sha256', implode('|', [$org->id, $event->value, $channel->value, $recipientType, $recipient->id, $subjectKey]));
            // INSERT ... ON CONFLICT DO NOTHING: a duplicate is skipped without poisoning an open transaction.
            $inserted = NotificationDelivery::insertOrIgnore([
                'organization_id' => $org->id,
                'event' => $event->value,
                'channel' => $channel->value,
                'recipient_type' => $recipientType,
                'recipient_id' => $recipient->id,
                'locale' => $locale,
                'subject' => $subject,
                'body' => $body,
                'idempotency_key' => $key,
                'keyboard' => $channel === NotificationChannel::Telegram && $telegramKeyboard ? json_encode($telegramKeyboard) : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted === 0) {
                continue; // already notified about this
            }

            SendNotificationDelivery::dispatch(NotificationDelivery::where('idempotency_key', $key)->value('id'))->afterCommit();
            $queued++;
        }

        return $queued;
    }

    private function reachable(Organization $org, Customer|User $recipient, NotificationChannel $channel): bool
    {
        if ($recipient instanceof Customer) {
            return match ($channel) {
                NotificationChannel::Telegram => $recipient->telegram_user_id !== null && $recipient->telegram_bot_id !== null && $recipient->telegram_revoked_at === null,
                NotificationChannel::Email => filled($recipient->email),
                NotificationChannel::Sms => filled($recipient->phone),
                NotificationChannel::Web => false, // customers have no in-app inbox yet
            };
        }

        return match ($channel) {
            NotificationChannel::Telegram => TelegramStaffLink::where('organization_id', $org->id)->whereNull('revoked_at')
                ->whereHas('membership', fn ($q) => $q->where('user_id', $recipient->id)->where('is_active', true))->exists(),
            NotificationChannel::Email => filled($recipient->email),
            NotificationChannel::Sms => false, // staff phone numbers are not modelled
            NotificationChannel::Web => true,
        };
    }

    private function localeFor(Organization $org, Customer|User $recipient): string
    {
        $locale = $recipient instanceof Customer ? $recipient->locale : null;

        return in_array($locale, ['uz', 'ru', 'en'], true) ? $locale : $org->default_locale;
    }

    /**
     * Tenant override first, then the built-in template for the locale, then English.
     *
     * @param  array<string, string|int>  $data
     * @return array{?string, string} subject, body
     */
    private function render(Organization $org, NotificationEvent $event, NotificationChannel $channel, string $locale, array $data): array
    {
        $override = NotificationTemplate::where('organization_id', $org->id)->where('event', $event->value)
            ->where('channel', $channel->value)->whereIn('locale', [$locale, 'en'])
            ->orderByRaw('locale = ? desc', [$locale])->first();

        $body = $override->body ?? trans("notifications.{$event->value}.body", [], $locale);
        $subject = $override->subject ?? trans("notifications.{$event->value}.subject", [], $locale);

        $replace = [];
        foreach ($data as $key => $value) {
            $replace[":$key"] = (string) $value;
        }

        return [strtr($subject, $replace), strtr($body, $replace)];
    }
}
