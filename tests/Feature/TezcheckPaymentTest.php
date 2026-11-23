<?php

namespace Tests\Feature;

use App\Domain\Booking\BookingPaymentStatus;
use App\Domain\Booking\BookingStatus;
use App\Domain\Booking\Models\Booking;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Payments\Models\Commission;
use App\Domain\Payments\Models\LedgerEntry;
use App\Domain\Payments\Models\Payment;
use App\Domain\Payments\Models\PaymentProviderAccount;
use App\Domain\Payments\Models\PaymentStateTransition;
use App\Domain\Payments\PaymentPurpose;
use App\Domain\Payments\PaymentService;
use App\Domain\Payments\PaymentState;
use App\Domain\Shared\Channel;
use App\Domain\Tenancy\Models\Branch;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Bill creation and webhook handling against the TEZCHECK adapter, with HTTP faked. */
class TezcheckPaymentTest extends IntegrationTestCase
{
    private object $t;

    private PaymentProviderAccount $account;

    private Booking $booking;

    // ---- bill creation -------------------------------------------------

    public function test_bill_is_created_with_the_documented_request(): void
    {
        $payment = $this->pendingPayment(['sign_requests' => true]);

        $this->assertSame(PaymentState::Pending, $payment->state);
        $this->assertSame('link_01A', $payment->provider_bill_id);
        $this->assertSame('https://tezcheck.uz/pay/link_01A', $payment->payment_url);
        $this->assertSame('bill:active', $payment->provider_state);
        $this->assertNotNull($payment->expires_at);
        $this->assertSame(BookingPaymentStatus::Unpaid, $this->booking->refresh()->payment_status);

        Http::assertSent(function (Request $request) use ($payment) {
            $timestamp = $request->header('X-TezCheck-Timestamp')[0] ?? '';
            $expectedSignature = 'v1='.hash_hmac('sha256', "{$timestamp}.POST./api/merchant/v1/bills.".hash('sha256', $request->body()), 'tz_key_alpha');

            return $request->method() === 'POST'
                && $request->url() === 'https://api.tezcheck.uz/api/merchant/v1/bills'
                && $request->hasHeader('Authorization', 'Bearer tz_key_alpha')
                && $request->hasHeader('X-Cash-Desk-Code', 'DESK-alpha')
                && $request->hasHeader('Idempotency-Key', $payment->idempotency_key)
                && $request->hasHeader('X-TezCheck-Signature', $expectedSignature)
                && $request['amount_minor'] === 5_000_000 // integer tiyin, never a decimal
                && $request['external_reference'] === $payment->reference
                && $request['return_url'] === 'https://alpha.example/return'
                && $request['title'] === 'Haircut';
        });
    }

    public function test_checkout_url_and_credentials_are_encrypted_and_never_serialized(): void
    {
        $payment = $this->pendingPayment();

        $this->assertStringNotContainsString('tezcheck.uz', DB::table('payments')->value('payment_url'));
        $this->assertStringNotContainsString('tz_key_alpha', DB::table('payment_provider_accounts')->value('credentials'));
        $this->assertArrayNotHasKey('credentials', $this->account->toArray());
        $this->assertArrayNotHasKey('payment_url', $payment->toArray());
        $this->assertArrayNotHasKey('idempotency_key', $payment->toArray());
    }

    public function test_branch_level_cash_desk_is_used_when_one_exists(): void
    {
        $this->t = $this->tenant('alpha');
        $this->tezcheckAccount($this->t); // organization-wide
        $this->tezcheckAccount($this->t, $this->t->branch, ['cash_desk_code' => 'DESK-central']);
        $this->fakeTezcheckBill();

        app(PaymentService::class)->initiateForBooking($this->booking($this->t), PaymentPurpose::Full, Channel::Web);

        Http::assertSent(fn (Request $request) => $request->hasHeader('X-Cash-Desk-Code', 'DESK-central'));
    }

    public function test_a_bill_rejected_by_the_provider_fails_the_payment(): void
    {
        $this->t = $this->tenant('alpha');
        $this->tezcheckAccount($this->t);
        Http::fake([self::TEZCHECK.'/bills' => Http::response(['error' => [
            'code' => 'payment_link.amount_out_of_range', 'message' => 'Amount out of range', 'status' => 422, 'request_id' => 'req_1', 'retryable' => false,
        ]], 422)]);

        $payment = app(PaymentService::class)->initiateForBooking($this->booking($this->t), PaymentPurpose::Deposit, Channel::Web);

        $this->assertSame(PaymentState::Failed, $payment->state);
        $this->assertSame('bill_rejected:payment_link.amount_out_of_range', $payment->failure_reason);
        $this->assertNull($payment->payment_url);
    }

    // ---- webhook verification -----------------------------------------

    public function test_a_signed_webhook_settles_the_payment_and_the_booking_together(): void
    {
        $payment = $this->pendingPayment();

        $this->tezcheckWebhook($this->account, $this->succeeded($payment, ['fee_minor' => 50_000, 'net_minor' => 4_950_000, 'sequence' => 3]))
            ->assertOk()->assertJsonPath('result', 'applied');

        $payment->refresh();
        $this->assertSame(PaymentState::Succeeded, $payment->state);
        $this->assertSame('succeeded', $payment->provider_state); // original provider state kept
        $this->assertSame('pay_01TEST', $payment->provider_payment_id);
        $this->assertSame(50_000, $payment->provider_fee_minor);
        $this->assertTrue($payment->livemode);
        $this->assertNotNull($payment->succeeded_at);

        $this->booking->refresh();
        $this->assertSame(BookingStatus::Confirmed, $this->booking->status);
        $this->assertSame(BookingPaymentStatus::DepositPaid, $this->booking->payment_status);
        $this->assertSame(5_000_000, $this->booking->paid_minor);

        $this->assertDatabaseHas('payment_state_transitions', ['payment_id' => $payment->id, 'from_state' => 'pending', 'to_state' => 'succeeded', 'source' => 'webhook']);
        $this->assertSame(500_000, Commission::sole()->amount_minor); // 10% of the captured amount
        $this->assertDatabaseHas('payment_webhook_events', ['status' => 'applied', 'payment_id' => $payment->id]);
    }

    public function test_webhooks_that_fail_authentication_change_nothing(): void
    {
        $payment = $this->pendingPayment();
        $data = $this->succeeded($payment);

        $this->tezcheckWebhook($this->account, $data, signature: 'v1='.str_repeat('0', 64))->assertUnauthorized();
        $this->tezcheckWebhook($this->account, $data, secret: 'whsec_beta')->assertUnauthorized();        // another tenant's secret
        $this->tezcheckWebhook($this->account, $data, timestamp: time() - 301)->assertUnauthorized();     // replay of an old delivery
        $this->tezcheckWebhook($this->account, $data, timestamp: time() + 301)->assertUnauthorized();
        $this->tezcheckWebhook($this->account, $data, signature: '')->assertUnauthorized();
        $this->postJson("/api/webhooks/payments/tezcheck/{$this->account->public_id}", ['id' => 'oev_1', 'data' => $data])->assertUnauthorized(); // unsigned

        $this->assertSame(PaymentState::Pending, $payment->refresh()->state);
        $this->assertSame(BookingPaymentStatus::Unpaid, $this->booking->refresh()->payment_status);
        $this->assertDatabaseCount('payment_webhook_events', 0);
        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public function test_any_secret_valid_during_rotation_is_accepted(): void
    {
        $payment = $this->pendingPayment(['credentials' => ['api_key' => 'tz_key_alpha', 'webhook_secrets' => ['whsec_old', 'whsec_new']]]);

        $this->tezcheckWebhook($this->account, $this->succeeded($payment), secret: 'whsec_new')->assertOk()->assertJsonPath('result', 'applied');
    }

    public function test_a_valid_signature_cannot_move_another_tenants_payment(): void
    {
        $payment = $this->pendingPayment();
        $betaAccount = $this->tezcheckAccount($this->tenant('beta'));

        // Authentic for Beta, but naming Alpha's bill and reference.
        $this->tezcheckWebhook($betaAccount, $this->succeeded($payment))->assertOk()->assertJsonPath('result', 'unmatched');

        $this->assertSame(PaymentState::Pending, $payment->refresh()->state);
    }

    public function test_a_test_environment_payment_never_settles_a_live_booking(): void
    {
        $payment = $this->pendingPayment();

        $this->tezcheckWebhook($this->account, $this->succeeded($payment, ['environment' => 'test']))
            ->assertOk()->assertJsonPath('result', 'rejected_environment');

        $this->assertSame(PaymentState::Pending, $payment->refresh()->state);
    }

    public function test_an_amount_that_differs_from_the_bill_is_flagged_not_applied(): void
    {
        $payment = $this->pendingPayment();

        $this->tezcheckWebhook($this->account, $this->succeeded($payment, ['amount_minor' => 5_000]))
            ->assertOk()->assertJsonPath('result', 'rejected_amount');

        $payment->refresh();
        $this->assertSame(PaymentState::Pending, $payment->state);
        $this->assertTrue($payment->requires_review);
        $this->assertSame('amount_mismatch', $payment->review_reason);
    }

    public function test_an_unknown_outcome_neither_fails_nor_settles_the_payment(): void
    {
        $payment = $this->pendingPayment();

        $this->tezcheckWebhook($this->account, $this->succeeded($payment, [
            'state' => 'failed', 'problem' => ['category' => 'timeout', 'unknown_reason' => 'provider_timeout'],
        ]))->assertOk();

        $this->assertSame(PaymentState::Pending, $payment->refresh()->state);
    }

    // ---- duplicates and ordering --------------------------------------

    public function test_a_duplicate_delivery_is_applied_exactly_once(): void
    {
        $payment = $this->pendingPayment();
        $data = $this->succeeded($payment, ['fee_minor' => 50_000]);

        $this->tezcheckWebhook($this->account, $data, eventId: 'oev_same')->assertOk()->assertJsonPath('result', 'applied');
        $snapshot = [LedgerEntry::count(), PaymentStateTransition::count(), NotificationDelivery::count()];

        // The provider retries with new headers but the same body id.
        $this->tezcheckWebhook($this->account, $data, eventId: 'oev_same')->assertOk()->assertJsonPath('result', 'duplicate');
        $this->tezcheckWebhook($this->account, $data, eventId: 'oev_same')->assertOk()->assertJsonPath('result', 'duplicate');

        $this->assertSame($snapshot, [LedgerEntry::count(), PaymentStateTransition::count(), NotificationDelivery::count()]);
        $this->assertSame(1, Commission::count());
        $this->assertSame(5_000_000, $this->booking->refresh()->paid_minor);
        $this->assertDatabaseCount('payment_webhook_events', 1);
    }

    public function test_the_same_fact_under_a_new_event_id_is_harmless(): void
    {
        $payment = $this->pendingPayment();
        $data = $this->succeeded($payment, ['sequence' => 2]);

        $this->tezcheckWebhook($this->account, $data)->assertJsonPath('result', 'applied');
        $this->tezcheckWebhook($this->account, $data)->assertJsonPath('result', 'stale');

        $this->assertSame(5_000_000, $this->booking->refresh()->paid_minor);
        $this->assertSame(1, NotificationDelivery::where('event', 'payment_succeeded')->count()); // the customer is told once
    }

    public function test_out_of_order_deliveries_cannot_undo_a_success(): void
    {
        $payment = $this->pendingPayment();

        $this->tezcheckWebhook($this->account, $this->succeeded($payment, ['sequence' => 5]))->assertJsonPath('result', 'applied');
        // Earlier events arriving late, with and without a sequence number.
        $this->tezcheckWebhook($this->account, $this->succeeded($payment, ['state' => 'processing', 'sequence' => 4]))->assertJsonPath('result', 'stale');
        $this->tezcheckWebhook($this->account, $this->succeeded($payment, ['state' => 'processing']))->assertJsonPath('result', 'stale');
        $this->tezcheckWebhook($this->account, $this->succeeded($payment, ['state' => 'failed', 'sequence' => 3]))->assertJsonPath('result', 'stale');
        $this->tezcheckWebhook($this->account, $this->succeeded($payment, ['state' => 'expired']))->assertJsonPath('result', 'stale');

        $this->assertSame(PaymentState::Succeeded, $payment->refresh()->state);
        $this->assertSame(BookingPaymentStatus::DepositPaid, $this->booking->refresh()->payment_status);
        $this->assertSame(2, PaymentStateTransition::where('payment_id', $payment->id)->count()); // created, succeeded
    }

    public function test_in_order_lifecycle_including_a_partial_refund(): void
    {
        $payment = $this->pendingPayment();

        $this->tezcheckWebhook($this->account, $this->succeeded($payment, ['state' => 'processing', 'sequence' => 1]))->assertJsonPath('result', 'applied');
        $this->assertSame(PaymentState::Processing, $payment->refresh()->state);
        $this->assertSame(BookingPaymentStatus::Unpaid, $this->booking->refresh()->payment_status); // processing is not paid

        $this->tezcheckWebhook($this->account, $this->succeeded($payment, ['sequence' => 2]))->assertJsonPath('result', 'applied');
        $this->tezcheckWebhook($this->account, $this->succeeded($payment, ['state' => 'partially_refunded', 'refunded_amount_minor' => 2_000_000, 'sequence' => 3]))
            ->assertJsonPath('result', 'applied');

        $payment->refresh();
        $this->assertSame(PaymentState::PartiallyRefunded, $payment->state);
        $this->assertSame(2_000_000, $payment->refunded_minor);
        $this->assertSame(2_000_000, $this->booking->refresh()->refunded_minor);
        $this->assertSame(12_000_000, $this->booking->outstandingMinor());
    }

    // ---- helpers -------------------------------------------------------

    private function pendingPayment(array $accountAttributes = [], ?Branch $branch = null): Payment
    {
        $this->t = $this->tenant('alpha');
        $this->account = $this->tezcheckAccount($this->t, $branch, $accountAttributes);
        $this->fakeTezcheckBill('link_01A');
        $this->booking = $this->booking($this->t);

        return app(PaymentService::class)->initiateForBooking($this->booking, PaymentPurpose::Deposit, Channel::Web, 'https://alpha.example/return');
    }

    /** @return array<string, mixed> webhook "data" for a successful payment of this bill */
    private function succeeded(Payment $payment, array $overrides = []): array
    {
        return $overrides + [
            'bill_id' => $payment->provider_bill_id,
            'external_reference' => $payment->reference,
            'amount_minor' => $payment->amount_minor,
            'state' => 'succeeded',
            'succeeded_at' => now()->toIso8601String(),
        ];
    }
}
