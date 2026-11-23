<?php

namespace Tests\Feature;

use App\Domain\Booking\BookingPaymentStatus;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Payments\Models\LedgerEntry;
use App\Domain\Payments\Models\Payment;
use App\Domain\Payments\Models\PaymentProviderAccount;
use App\Domain\Payments\PaymentPurpose;
use App\Domain\Payments\PaymentService;
use App\Domain\Payments\PaymentState;
use App\Domain\Payments\ReconciliationService;
use App\Domain\Shared\Channel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

class PaymentRecoveryAndReconciliationTest extends IntegrationTestCase
{
    // ---- failed payment recovery --------------------------------------

    public function test_a_network_failure_during_bill_creation_is_recovered_with_the_same_idempotency_key(): void
    {
        $t = $this->tenant('alpha');
        $this->tezcheckAccount($t);
        $seen = [];
        Http::fake(function (Request $request) use (&$seen) {
            $seen[] = [$request->header('Idempotency-Key')[0], $request->body()];
            if (count($seen) === 1) {
                throw new ConnectionException('Operation timed out');
            }

            return Http::response(['data' => ['bill' => ['id' => 'link_01R', 'state' => 'active', 'available_until' => now()->addMinutes(30)->toIso8601String()], 'payment_url' => 'https://tezcheck.uz/pay/link_01R']], 201);
        });

        // The customer-facing call does not blow up; the payment simply has no link yet.
        $payment = app(PaymentService::class)->initiateForBooking($this->booking($t), PaymentPurpose::Deposit, Channel::Web, 'https://alpha.example/r');
        $this->assertSame(PaymentState::Pending, $payment->state);
        $this->assertNull($payment->provider_bill_id);
        $this->assertNull($payment->payment_url);

        $this->assertSame(1, app(PaymentService::class)->recoverBills());

        $payment->refresh();
        $this->assertSame('link_01R', $payment->provider_bill_id);
        $this->assertSame('https://tezcheck.uz/pay/link_01R', $payment->payment_url);
        $this->assertCount(2, $seen);
        $this->assertSame($seen[0], $seen[1]); // same key, byte-identical body: the provider cannot create two bills
        $this->assertSame(1, Payment::count());
    }

    public function test_a_provider_5xx_is_retried_rather_than_treated_as_a_rejection(): void
    {
        $t = $this->tenant('alpha');
        $this->tezcheckAccount($t);
        Http::fake([self::TEZCHECK.'/bills' => Http::sequence()
            ->push(['error' => ['code' => 'server.internal_error', 'retryable' => true]], 500)
            ->push(['data' => ['bill' => ['id' => 'link_01S', 'state' => 'active'], 'payment_url' => 'https://tezcheck.uz/pay/link_01S']], 201)]);

        $payment = app(PaymentService::class)->initiateForBooking($this->booking($t), PaymentPurpose::Deposit, Channel::Web);
        $this->assertSame(PaymentState::Pending, $payment->state);

        app(PaymentService::class)->recoverBills();
        $this->assertSame('link_01S', $payment->refresh()->provider_bill_id);
    }

    public function test_bill_recovery_stops_before_the_idempotency_window_closes(): void
    {
        $t = $this->tenant('alpha');
        $this->tezcheckAccount($t);
        Http::fake(fn () => throw new ConnectionException('down'));
        $payment = app(PaymentService::class)->initiateForBooking($this->booking($t, hoursFromNow: 72), PaymentPurpose::Deposit, Channel::Web);

        $this->travel(24)->hours();
        app(PaymentService::class)->recoverBills();

        $payment->refresh();
        $this->assertSame(PaymentState::Failed, $payment->state);
        $this->assertTrue($payment->requires_review); // a bill may exist at the provider; a human must look
    }

    public function test_a_failed_payment_releases_the_booking_for_another_attempt(): void
    {
        $t = $this->tenant('alpha');
        $this->fakeAccount($t);
        $booking = $this->booking($t);
        $first = app(PaymentService::class)->initiateForBooking($booking, PaymentPurpose::Deposit, Channel::Web);

        $this->fakeGateway->setState($first->provider_bill_id, PaymentState::Failed);
        app(ReconciliationService::class)->reconcilePayment($first);

        $this->assertSame(PaymentState::Failed, $first->refresh()->state);
        $this->assertSame(BookingPaymentStatus::Unpaid, $booking->refresh()->payment_status);
        $this->assertSame(1, NotificationDelivery::where('event', 'payment_failed')->count());

        $second = app(PaymentService::class)->initiateForBooking($booking, PaymentPurpose::Deposit, Channel::Web);
        $this->assertNotSame($first->reference, $second->reference);
        $this->assertSame(PaymentState::Pending, $second->state);
        $this->assertNotNull($second->payment_url);
    }

    public function test_money_arriving_after_a_failure_is_recorded_and_flagged(): void
    {
        $t = $this->tenant('alpha');
        $this->fakeAccount($t);
        $booking = $this->booking($t);
        $payment = app(PaymentService::class)->initiateForBooking($booking, PaymentPurpose::Deposit, Channel::Web);
        $this->fakeGateway->setState($payment->provider_bill_id, PaymentState::Failed);
        app(ReconciliationService::class)->reconcilePayment($payment);

        $this->fakeGateway->setState($payment->provider_bill_id, PaymentState::Succeeded);
        app(ReconciliationService::class)->reconcilePayment($payment);

        $payment->refresh();
        $this->assertSame(PaymentState::Succeeded, $payment->state);
        $this->assertTrue($payment->requires_review);
        $this->assertSame('paid_after_failed', $payment->review_reason);
        $this->assertSame(5_000_000, $booking->refresh()->paid_minor); // the money is never lost from the books
    }

    public function test_an_abandoned_checkout_expires_only_after_the_provider_confirms_it_was_not_paid(): void
    {
        $t = $this->tenant('alpha');
        $this->fakeAccount($t);
        $abandoned = app(PaymentService::class)->initiateForBooking($this->booking($t, hoursFromNow: 48), PaymentPurpose::Deposit, Channel::Web);
        $paidLate = app(PaymentService::class)->initiateForBooking($this->booking($t, hoursFromNow: 49), PaymentPurpose::Deposit, Channel::TelegramBot);

        $this->travel(31)->minutes();
        $this->fakeGateway->setState($abandoned->provider_bill_id, PaymentState::Expired);
        $this->fakeGateway->setState($paidLate->provider_bill_id, PaymentState::Succeeded); // bill lapsed on our clock, but it was paid

        $this->assertSame(1, app(PaymentService::class)->expireStale());

        $this->assertSame(PaymentState::Expired, $abandoned->refresh()->state);
        $this->assertSame(PaymentState::Succeeded, $paidLate->refresh()->state);
        $this->assertSame(BookingPaymentStatus::Unpaid, $abandoned->booking->refresh()->payment_status);

        // The customer can start over with a fresh bill.
        $retry = app(PaymentService::class)->initiateForBooking($abandoned->booking, PaymentPurpose::Deposit, Channel::Web);
        $this->assertNotSame($abandoned->reference, $retry->reference);
    }

    // ---- reconciliation ------------------------------------------------

    public function test_a_lost_webhook_is_recovered_by_reconciling_the_payment(): void
    {
        [$t, $account, $payment] = $this->tezcheckPending();
        Http::fake([self::TEZCHECK.'/bills/link_01A' => Http::response(['data' => [
            'bill' => ['id' => 'link_01A', 'state' => 'exhausted', 'paid' => true, 'external_reference' => $payment->reference, 'amount_minor' => 5_000_000, 'livemode' => true],
            'payment' => ['id' => 'pay_77', 'state' => 'succeeded', 'amount_minor' => 5_000_000, 'fee_minor' => 50_000, 'net_minor' => 4_950_000, 'refunded_amount_minor' => 0, 'livemode' => true, 'succeeded_at' => now()->toIso8601String()],
        ]])]);

        Sanctum::actingAs($t->manager->user);
        $this->postJson("/api/v1/organizations/alpha/payments/{$payment->reference}/reconcile")
            ->assertOk()->assertJsonPath('result', 'applied')->assertJsonPath('payment.state', 'succeeded');

        $payment->refresh();
        $this->assertSame('pay_77', $payment->provider_payment_id);
        $this->assertNotNull($payment->last_reconciled_at);
        $this->assertSame(BookingPaymentStatus::DepositPaid, $payment->booking->payment_status);
        $this->assertDatabaseHas('payment_state_transitions', ['payment_id' => $payment->id, 'to_state' => 'succeeded', 'source' => 'reconciliation']);
        // Bill retrieval is a POST in this API.
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/bills/link_01A'));
    }

    public function test_account_reconciliation_applies_the_feed_and_reports_what_it_cannot_match(): void
    {
        [, $account, $payment] = $this->tezcheckPending();
        Http::fake([self::TEZCHECK.'/transactions' => Http::response([
            'data' => [
                ['id' => 'pay_1', 'state' => 'succeeded', 'amount_minor' => 5_000_000, 'fee_minor' => 50_000, 'net_minor' => 4_950_000, 'refunded_amount_minor' => 0, 'external_reference' => $payment->reference, 'livemode' => true, 'problem' => null],
                ['id' => 'pay_x', 'state' => 'succeeded', 'amount_minor' => 777_00, 'external_reference' => 'made-in-the-dashboard', 'livemode' => true, 'problem' => null],
            ],
            'meta' => ['limit' => 100, 'has_more' => false, 'next_cursor' => null],
        ])]);

        $run = app(ReconciliationService::class)->reconcileAccount($account);

        $this->assertSame(2, $run->checked);
        $this->assertSame(1, $run->updated);
        $this->assertSame('pay_x', $run->unmatched[0]['provider_payment_id']);
        $this->assertSame(PaymentState::Succeeded, $payment->refresh()->state);

        // A second run finds nothing left to do.
        $this->assertSame(0, app(ReconciliationService::class)->reconcileAccount($account)->updated);
    }

    public function test_a_fee_learned_later_is_posted_as_an_adjustment_not_an_edit(): void
    {
        [, $account, $payment] = $this->tezcheckPending();

        // The webhook reports success without fee figures.
        $this->tezcheckWebhook($account, ['bill_id' => 'link_01A', 'external_reference' => $payment->reference, 'amount_minor' => 5_000_000])->assertOk();
        $this->assertNull($payment->refresh()->provider_fee_minor);
        $original = LedgerEntry::orderBy('id')->get()->map->only(['id', 'account', 'debit_minor', 'credit_minor'])->all();
        $this->assertSame(['payment_captured'], LedgerEntry::distinct()->pluck('type')->all());

        Http::fake([self::TEZCHECK.'/bills/link_01A' => Http::response(['data' => [
            'bill' => ['id' => 'link_01A', 'state' => 'exhausted', 'paid' => true],
            'payment' => ['id' => 'pay_01TEST', 'state' => 'succeeded', 'amount_minor' => 5_000_000, 'fee_minor' => 50_000, 'net_minor' => 4_950_000, 'livemode' => true],
        ]])]);
        app(ReconciliationService::class)->reconcilePayment($payment);

        $this->assertSame(50_000, $payment->refresh()->provider_fee_minor);
        $adjustment = LedgerEntry::where('type', 'fee_adjustment')->get();
        $this->assertSame(50_000, $adjustment->firstWhere('account', 'provider_fees')->debit_minor);
        $this->assertSame(50_000, $adjustment->firstWhere('account', 'provider_clearing')->credit_minor);
        $this->assertSame($original, LedgerEntry::where('type', 'payment_captured')->orderBy('id')->get()->map->only(['id', 'account', 'debit_minor', 'credit_minor'])->all());
        $this->assertSame((int) LedgerEntry::sum('debit_minor'), (int) LedgerEntry::sum('credit_minor'));
    }

    /** @return array{object, PaymentProviderAccount, Payment} */
    private function tezcheckPending(): array
    {
        $t = $this->tenant('alpha');
        $account = $this->tezcheckAccount($t);
        $this->fakeTezcheckBill('link_01A');
        $payment = app(PaymentService::class)->initiateForBooking($this->booking($t), PaymentPurpose::Deposit, Channel::Web);

        return [$t, $account, $payment];
    }
}
