<?php

namespace Tests\Feature;

use App\Domain\Notifications\Channels\ChannelSender;
use App\Domain\Notifications\Channels\LogSmsSender;
use App\Domain\Notifications\Jobs\SendNotificationDelivery;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Notifications\Models\NotificationSetting;
use App\Domain\Notifications\Models\NotificationTemplate;
use App\Domain\Notifications\NotificationDispatcher;
use App\Domain\Notifications\NotificationEvent;
use App\Domain\Telegram\Models\TelegramBot;
use App\Domain\Telegram\TelegramClient;
use App\Domain\Tenancy\Models\Customer;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

class NotificationTest extends IntegrationTestCase
{
    private const DATA = ['service' => 'Haircut', 'time' => '21.11.2026 11:00', 'branch' => 'Central', 'total' => '150 000 UZS', 'customer' => 'Ali'];

    public function test_delivery_uses_the_recipients_language_and_reachable_channels(): void
    {
        $t = $this->tenant('alpha');
        $bot = $this->bot($t);
        $customer = Customer::create(['organization_id' => $t->org->id, 'name' => 'Ali', 'locale' => 'uz', 'telegram_user_id' => 42, 'telegram_bot_id' => $bot->id, 'phone' => '+998901112233']);

        $queued = app(NotificationDispatcher::class)->notify($t->org, NotificationEvent::BookingConfirmed, $customer, self::DATA + ['link' => 'https://broner.test/booking/1'], 'booking:1');

        $this->assertSame(1, $queued); // Telegram only: no e-mail address, SMS is opt-in
        $this->assertSame('Tasdiqlandi: Haircut, 21.11.2026 11:00, Central. Batafsil: https://broner.test/booking/1', $this->telegram->last(42)['text']);
        $this->assertDatabaseHas('notification_deliveries', ['channel' => 'telegram', 'locale' => 'uz', 'status' => 'sent', 'attempts' => 1]);
    }

    public function test_tenant_templates_and_settings_override_the_defaults(): void
    {
        $t = $this->tenant('alpha');
        $bot = $this->bot($t);
        $customer = Customer::create(['organization_id' => $t->org->id, 'name' => 'Ali', 'locale' => 'en', 'email' => 'ali@example.test', 'telegram_user_id' => 42, 'telegram_bot_id' => $bot->id]);
        NotificationTemplate::create(['organization_id' => $t->org->id, 'event' => 'booking_confirmed', 'channel' => 'telegram', 'locale' => 'en', 'body' => 'See you at :branch, :customer!']);
        NotificationSetting::create(['organization_id' => $t->org->id, 'event' => 'booking_confirmed', 'channel' => 'email', 'enabled' => false]);

        app(NotificationDispatcher::class)->notify($t->org, NotificationEvent::BookingConfirmed, $customer, self::DATA, 'booking:1');

        $this->assertSame('See you at Central, Ali!', $this->telegram->last(42)['text']);
        $this->assertSame(['telegram'], NotificationDelivery::pluck('channel')->map->value->all());

        // Another tenant is unaffected by Alpha's template.
        $beta = $this->tenant('beta');
        $betaCustomer = Customer::create(['organization_id' => $beta->org->id, 'name' => 'Vali', 'telegram_user_id' => 43, 'telegram_bot_id' => $this->bot($beta, 'beta_bot')->id]);
        app(NotificationDispatcher::class)->notify($beta->org, NotificationEvent::BookingConfirmed, $betaCustomer, self::DATA, 'booking:9');
        $this->assertStringStartsWith('Confirmed: Haircut', $this->telegram->last(43)['text']);
    }

    public function test_the_same_event_never_notifies_twice(): void
    {
        $t = $this->tenant('alpha');
        $customer = Customer::create(['organization_id' => $t->org->id, 'name' => 'Ali', 'telegram_user_id' => 42, 'telegram_bot_id' => $this->bot($t)->id]);
        $dispatcher = app(NotificationDispatcher::class);

        $this->assertSame(1, $dispatcher->notify($t->org, NotificationEvent::PaymentSucceeded, $customer, ['amount' => '1', 'service' => 'x', 'reference' => 'r'], 'payment:7'));
        $this->assertSame(0, $dispatcher->notify($t->org, NotificationEvent::PaymentSucceeded, $customer, ['amount' => '1', 'service' => 'x', 'reference' => 'r'], 'payment:7'));
        $this->assertSame(1, $dispatcher->notify($t->org, NotificationEvent::PaymentSucceeded, $customer, ['amount' => '1', 'service' => 'x', 'reference' => 'r'], 'payment:8'));

        $this->assertCount(2, $this->telegram->sent);
    }

    public function test_a_failed_send_is_tracked_retried_and_not_repeated_after_success(): void
    {
        Queue::fake(); // drive the job by hand, as the queue worker would across attempts
        $t = $this->tenant('alpha');
        $customer = Customer::create(['organization_id' => $t->org->id, 'name' => 'Ali', 'telegram_user_id' => 42, 'telegram_bot_id' => $this->bot($t)->id]);
        app(NotificationDispatcher::class)->notify($t->org, NotificationEvent::BookingReminder, $customer, self::DATA, 'booking:1');
        $delivery = NotificationDelivery::sole();
        $job = new SendNotificationDelivery($delivery->id);

        $failing = new class implements TelegramClient
        {
            public function sendMessage(TelegramBot $bot, int $chatId, string $text, array $inlineKeyboard = []): void
            {
                throw new RuntimeException('Telegram sendMessage failed: HTTP 502');
            }

            public function answerCallback(TelegramBot $bot, string $callbackQueryId): void {}

            public function setWebhook(TelegramBot $bot, string $url): void {}
        };

        try {
            $job->handle(new ChannelSender($failing, new LogSmsSender));
            $this->fail('The job swallowed a send failure instead of letting the queue retry.');
        } catch (RuntimeException) {
        }
        $this->assertSame(['pending', 1, 'Telegram sendMessage failed: HTTP 502'], [$delivery->refresh()->status, $delivery->attempts, $delivery->last_error]);

        $job->handle(app(ChannelSender::class));
        $this->assertSame(['sent', 2, null], [$delivery->refresh()->status, $delivery->attempts, $delivery->last_error]);

        $job->handle(app(ChannelSender::class)); // a duplicate job run after success
        $this->assertCount(1, $this->telegram->sent);

        // Retries exhausted on another delivery: it ends up marked failed, not stuck pending.
        app(NotificationDispatcher::class)->notify($t->org, NotificationEvent::BookingReminder, $customer, self::DATA, 'booking:2');
        $second = NotificationDelivery::latest('id')->first();
        (new SendNotificationDelivery($second->id))->failed(new RuntimeException('gave up'));
        $this->assertSame('failed', $second->refresh()->status);
    }

    public function test_booking_events_reach_the_customer_and_the_right_staff(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');

        $this->booking($alpha);

        $recipients = NotificationDelivery::where('event', 'booking_created')->where('channel', 'web')->pluck('recipient_id')->all();
        $this->assertEqualsCanonicalizing([$alpha->owner->user_id, $alpha->manager->user_id], $recipients); // not the employee, and nobody from Beta
        $this->assertSame(0, NotificationDelivery::where('organization_id', $beta->org->id)->count());
        $this->assertSame(1, NotificationDelivery::where('event', 'booking_created')->where('recipient_type', 'customer')->where('channel', 'email')->count());
    }
}
