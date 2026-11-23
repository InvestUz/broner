<?php

namespace Tests\Feature;

use App\Domain\Booking\BookingPaymentStatus;
use App\Domain\Booking\BookingStatus;
use App\Domain\Booking\Models\Booking;
use App\Domain\Payments\Models\Payment;
use App\Domain\Payments\PaymentState;
use App\Domain\Payments\ReconciliationService;
use App\Domain\Shared\Channel;
use App\Domain\Telegram\Models\TelegramBot;

class TelegramBookingTest extends IntegrationTestCase
{
    private const USER = 555001;

    public function test_customer_books_and_pays_through_the_bot(): void
    {
        $t = $this->tenant('alpha');
        $this->fakeAccount($t);
        $bot = $this->bot($t);

        $this->tgText($bot, self::USER, '/start')->assertOk();
        $this->assertStringContainsString('Welcome to Alpha', $this->telegram->last(self::USER)['text']);
        $this->assertSame(['book', 'my'], $this->telegram->lastButtons(self::USER));

        $this->tgTap($bot, self::USER, 'book');
        $this->assertSame(["svc:{$t->service->id}"], $this->telegram->lastButtons(self::USER));
        $this->tgTap($bot, self::USER, "svc:{$t->service->id}");
        $this->assertSame(["br:{$t->branch->id}"], $this->telegram->lastButtons(self::USER));
        $this->tgTap($bot, self::USER, "br:{$t->branch->id}");
        $this->assertSame(["emp:{$t->employee->id}"], $this->telegram->lastButtons(self::USER));
        $this->tgTap($bot, self::USER, "emp:{$t->employee->id}");
        $this->assertCount(7, $this->telegram->lastButtons(self::USER));
        $this->tgTap($bot, self::USER, 'day:2026-11-21');
        $this->assertContains('slot:1100', $this->telegram->lastButtons(self::USER));
        $this->tgTap($bot, self::USER, 'slot:1100');

        $booking = Booking::sole();
        $this->assertSame(Channel::TelegramBot, $booking->channel);
        $this->assertSame('2026-11-21 06:00:00', $booking->starts_at->utc()->toDateTimeString()); // 11:00 Tashkent
        $this->assertSame(self::USER, (int) $booking->customer->telegram_user_id);
        $this->assertSame(BookingStatus::Pending, $booking->status);
        $this->assertSame(["pay:{$booking->id}:d", "pay:{$booking->id}:f"], $this->telegram->lastButtons(self::USER));

        // The payment link arrives in the chat as a URL button.
        $this->tgTap($bot, self::USER, "pay:{$booking->id}:d");
        $payment = Payment::sole();
        $this->assertSame(Channel::TelegramBot, $payment->channel);
        $this->assertSame(5_000_000, $payment->amount_minor);
        $this->assertSame([$payment->payment_url], $this->telegram->lastButtons(self::USER));
        $this->assertSame(BookingPaymentStatus::Unpaid, $booking->refresh()->payment_status);

        // Only the provider's confirmation settles it; the customer is then told in Telegram.
        $this->fakeGateway->setState($payment->provider_bill_id, PaymentState::Succeeded, feeMinor: 50_000);
        $this->assertSame('applied', app(ReconciliationService::class)->reconcilePayment($payment));

        $booking->refresh();
        $this->assertSame(BookingStatus::Confirmed, $booking->status);
        $this->assertSame(BookingPaymentStatus::DepositPaid, $booking->payment_status);
        $texts = implode("\n", array_column($this->telegram->sent, 'text'));
        $this->assertStringContainsString('Payment of 50 000 UZS for Haircut received', $texts);
        $this->assertStringContainsString('Confirmed: Haircut on 21.11.2026 11:00', $texts);
    }

    public function test_customer_reschedules_and_cancels_through_the_bot(): void
    {
        $t = $this->tenant('alpha');
        $bot = $this->bot($t);
        $booking = $this->bookViaBot($bot, $t, '1100');

        $this->tgTap($bot, self::USER, 'my');
        $buttons = $this->telegram->lastButtons(self::USER);
        $this->assertContains("rs:{$booking->id}", $buttons);
        $this->assertContains("cancel:{$booking->id}", $buttons);

        $this->tgTap($bot, self::USER, "rs:{$booking->id}");
        $this->tgTap($bot, self::USER, 'day:2026-11-22');
        $this->tgTap($bot, self::USER, 'slot:1500');
        $this->assertSame('2026-11-22 10:00:00', $booking->refresh()->starts_at->utc()->toDateTimeString());
        $this->assertDatabaseCount('bookings', 1);

        $this->tgTap($bot, self::USER, "cancel:{$booking->id}");
        $this->assertSame(BookingStatus::Cancelled, $booking->refresh()->status);
        $this->assertStringContainsString('cancelled', $this->telegram->last(self::USER)['text']);
    }

    public function test_a_slot_taken_on_the_web_cannot_be_booked_in_the_bot(): void
    {
        $t = $this->tenant('alpha');
        $bot = $this->bot($t);
        $this->booking($t, Channel::Web, hoursFromNow: 25); // 2026-11-21 11:00 Tashkent

        foreach (["svc:{$t->service->id}", "br:{$t->branch->id}", "emp:{$t->employee->id}", 'day:2026-11-21'] as $tap) {
            $this->tgTap($bot, self::USER, $tap);
        }
        $this->assertNotContains('slot:1100', $this->telegram->lastButtons(self::USER));

        // Even a stale button is refused by the shared booking rules.
        $this->tgTap($bot, self::USER, 'slot:1100');
        $this->assertStringContainsString('just taken', $this->telegram->last(self::USER)['text']);
        $this->assertDatabaseCount('bookings', 1);
    }

    private function bookViaBot(TelegramBot $bot, object $t, string $slot): Booking
    {
        foreach (["svc:{$t->service->id}", "br:{$t->branch->id}", "emp:{$t->employee->id}", 'day:2026-11-21', "slot:$slot"] as $tap) {
            $this->tgTap($bot, self::USER, $tap)->assertOk();
        }

        return Booking::sole();
    }
}
