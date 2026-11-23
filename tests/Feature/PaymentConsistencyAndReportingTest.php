<?php

namespace Tests\Feature;

use App\Domain\Booking\BookingPaymentStatus;
use App\Domain\Booking\BookingService;
use App\Domain\Booking\BookingStatus;
use App\Domain\Payments\Models\LedgerEntry;
use App\Domain\Payments\Models\Payment;
use App\Domain\Payments\Models\PaymentStateTransition;
use App\Domain\Payments\Models\Refund;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentPurpose;
use App\Domain\Payments\PaymentService;
use App\Domain\Payments\PaymentState;
use App\Domain\Payments\ReconciliationService;
use App\Domain\Shared\Channel;
use App\Domain\Shared\DomainException;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Role;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LogicException;

class PaymentConsistencyAndReportingTest extends IntegrationTestCase
{
    // ---- booking and payment consistency ------------------------------

    public function test_deposit_then_balance_keep_booking_payments_and_ledger_in_step(): void
    {
        $t = $this->tenant('alpha');
        $this->fakeAccount($t);
        $booking = $this->booking($t);

        $deposit = $this->payOnline($booking, PaymentPurpose::Deposit);
        $booking->refresh();
        $this->assertSame([BookingStatus::Confirmed, BookingPaymentStatus::DepositPaid, 5_000_000, 10_000_000],
            [$booking->status, $booking->payment_status, $booking->paid_minor, $booking->outstandingMinor()]);

        $balance = $this->payOnline($booking, PaymentPurpose::Full);
        $this->assertSame(10_000_000, $balance->amount_minor); // "full" means what is still owed
        $booking->refresh();
        $this->assertSame([BookingPaymentStatus::Paid, 15_000_000, 0], [$booking->payment_status, $booking->paid_minor, $booking->outstandingMinor()]);

        // Booking totals equal the sum of captured payments, and the ledger balances.
        $this->assertSame($booking->paid_minor, (int) Payment::whereNotNull('succeeded_at')->sum('amount_minor'));
        $this->assertSame((int) LedgerEntry::sum('debit_minor'), (int) LedgerEntry::sum('credit_minor'));
        $this->assertSame(15_000_000, (int) LedgerEntry::where('account', 'merchant_revenue')->sum('credit_minor'));

        // Nothing more can be charged.
        try {
            app(PaymentService::class)->initiateForBooking($booking, PaymentPurpose::Full, Channel::Web);
            $this->fail('A fully paid booking accepted another payment.');
        } catch (DomainException $e) {
            $this->assertSame('payment.invalid_amount', $e->errorCode);
        }
    }

    public function test_a_pending_payment_does_not_confirm_or_pay_the_booking(): void
    {
        $t = $this->tenant('alpha');
        $this->fakeAccount($t);
        $booking = $this->booking($t);

        app(PaymentService::class)->initiateForBooking($booking, PaymentPurpose::Full, Channel::Web);

        $booking->refresh();
        $this->assertSame([BookingStatus::Pending, BookingPaymentStatus::Unpaid, 0], [$booking->status, $booking->payment_status, $booking->paid_minor]);
        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public function test_cash_payment_and_refunds_are_recorded_and_balance(): void
    {
        $t = $this->tenant('alpha');
        $booking = $this->booking($t);
        Sanctum::actingAs($t->manager->user);

        $payment = $this->postJson("/api/v1/organizations/alpha/bookings/{$booking->reference}/offline-payments", ['amount_minor' => 15_000_000, 'method' => 'cash'])
            ->assertCreated()->assertJsonPath('payment.state', 'succeeded')->json('payment');
        $this->assertDatabaseHas('payments', ['reference' => $payment['reference'], 'provider' => 'offline', 'method' => 'cash', 'recorded_by_user_id' => $t->manager->user_id]);
        $this->assertSame(BookingPaymentStatus::Paid, $booking->refresh()->payment_status);
        $this->assertSame(BookingStatus::Confirmed, $booking->status);

        $refundUrl = "/api/v1/organizations/alpha/payments/{$payment['reference']}/refunds";
        $this->postJson($refundUrl, ['amount_minor' => 5_000_000, 'reason' => 'Shorter service'])->assertCreated()->assertJsonPath('refund.status', 'succeeded');
        $booking->refresh();
        $this->assertSame([5_000_000, 5_000_000, BookingPaymentStatus::DepositPaid], [$booking->refunded_minor, $booking->outstandingMinor(), $booking->payment_status]);
        $this->assertSame(PaymentState::PartiallyRefunded, Payment::sole()->state);

        $this->postJson($refundUrl, ['amount_minor' => 10_000_001])->assertStatus(422); // more than remains
        $this->postJson($refundUrl, ['amount_minor' => 10_000_000])->assertCreated();
        $this->assertSame(PaymentState::Refunded, Payment::sole()->state);
        $this->assertSame(BookingPaymentStatus::Refunded, $booking->refresh()->payment_status);

        // Everything that came into the cash drawer went back out, and the books balance.
        $this->assertSame(0, (int) LedgerEntry::where('account', 'cash_drawer')->sum('debit_minor') - (int) LedgerEntry::where('account', 'cash_drawer')->sum('credit_minor'));
        $this->assertSame((int) LedgerEntry::sum('debit_minor'), (int) LedgerEntry::sum('credit_minor'));
    }

    public function test_an_online_refund_moves_money_only_when_the_provider_reports_it(): void
    {
        $t = $this->tenant('alpha');
        $account = $this->tezcheckAccount($t);
        $this->fakeTezcheckBill('link_01A');
        $booking = $this->booking($t);
        $payment = app(PaymentService::class)->initiateForBooking($booking, PaymentPurpose::Deposit, Channel::Web);
        $event = ['bill_id' => 'link_01A', 'external_reference' => $payment->reference, 'amount_minor' => 5_000_000];
        $this->tezcheckWebhook($account, $event + ['sequence' => 1])->assertOk();

        // TEZCHECK documents no refund endpoint, so the request is queued for manual handling.
        $refund = app(PaymentService::class)->refund($payment, 2_000_000, $t->owner->user, 'Customer request');
        $this->assertSame('manual_required', $refund->status);
        $this->assertSame([PaymentState::Succeeded, 0], [$payment->refresh()->state, $payment->refunded_minor]);
        $this->assertSame(0, $booking->refresh()->refunded_minor);

        $this->tezcheckWebhook($account, $event + ['state' => 'partially_refunded', 'refunded_amount_minor' => 2_000_000, 'sequence' => 2])->assertOk();
        $this->assertSame('succeeded', $refund->refresh()->status);
        $this->assertSame([PaymentState::PartiallyRefunded, 2_000_000], [$payment->refresh()->state, $payment->refunded_minor]);
        $this->assertSame(2_000_000, $booking->refresh()->refunded_minor);
        $this->assertSame(1, Refund::count());
    }

    public function test_cancelling_a_booking_does_not_silently_touch_money(): void
    {
        $t = $this->tenant('alpha');
        $this->fakeAccount($t);
        $booking = $this->booking($t);
        $this->payOnline($booking, PaymentPurpose::Deposit);

        app(BookingService::class)->cancel($booking->refresh());

        $this->assertSame(BookingStatus::Cancelled, $booking->refresh()->status);
        $this->assertSame(BookingPaymentStatus::DepositPaid, $booking->payment_status); // the deposit is still held until refunded explicitly
        $this->assertSame(PaymentState::Succeeded, Payment::sole()->state);
    }

    public function test_financial_audit_tables_are_append_only(): void
    {
        $t = $this->tenant('alpha');
        $this->fakeAccount($t);
        $this->payOnline($this->booking($t), PaymentPurpose::Deposit);

        foreach ([LedgerEntry::class, PaymentStateTransition::class] as $model) {
            try {
                $model::first()->update(['organization_id' => 999]);
                $this->fail("$model was updated through the model.");
            } catch (LogicException) {
            }
        }
        // Even code that bypasses the models is stopped by the database.
        foreach (['ledger_entries', 'payment_state_transitions'] as $table) {
            foreach (['update' => fn () => DB::table($table)->update(['organization_id' => 999]), 'delete' => fn () => DB::table($table)->delete()] as $operation => $attempt) {
                try {
                    $attempt();
                    $this->fail("$table allowed a raw $operation.");
                } catch (QueryException $e) {
                    $this->assertStringContainsString('append-only', $e->getMessage());
                }
            }
        }
    }

    // ---- branch-level payment reporting -------------------------------

    public function test_branch_report_separates_gross_fees_and_net_per_branch_and_method(): void
    {
        $t = $this->tenant('alpha', ['platform_fee_bps' => 250]); // 2.5% platform fee for this tenant
        $north = Branch::create(['organization_id' => $t->org->id, 'name' => 'North']);
        $northEmployee = $this->staff($t->org, Role::Employee, $north);
        $account = $this->tezcheckAccount($t);
        $this->fakeTezcheckBill('link_01A');

        // Central branch: online deposit, provider fee 50 000 tiyin.
        $online = app(PaymentService::class)->initiateForBooking($this->booking($t), PaymentPurpose::Deposit, Channel::Web);
        $this->tezcheckWebhook($account, ['bill_id' => 'link_01A', 'external_reference' => $online->reference, 'amount_minor' => 5_000_000, 'fee_minor' => 50_000, 'net_minor' => 4_950_000])->assertOk();
        // North branch: cash in full, recorded by the owner.
        app(PaymentService::class)->recordOffline($this->booking($t, hoursFromNow: 26, branch: $north, employee: $northEmployee), 15_000_000, PaymentMethod::Cash, $t->owner->user);

        Sanctum::actingAs($t->owner->user);
        $rows = $this->getJson('/api/v1/organizations/alpha/reports/branch-payments')->assertOk()->json('rows');

        $this->assertSame([
            ['branch_id' => $t->branch->id, 'method' => 'online', 'payments' => 1, 'gross_minor' => 5_000_000, 'provider_fees_minor' => 50_000, 'fee_unknown' => 0, 'platform_fees_minor' => 125_000, 'refunded_minor' => 0, 'net_minor' => 4_825_000],
            ['branch_id' => $north->id, 'method' => 'cash', 'payments' => 1, 'gross_minor' => 15_000_000, 'provider_fees_minor' => 0, 'fee_unknown' => 0, 'platform_fees_minor' => 0, 'refunded_minor' => 0, 'net_minor' => 15_000_000], // taken at the desk: no platform fee
        ], $rows);

        // The ledger agrees with the report on what the platform earned.
        $this->assertSame(125_000, (int) LedgerEntry::where('account', 'platform_fees')->sum('credit_minor'));

        // A manager bound to the central branch sees only that branch.
        Sanctum::actingAs($t->manager->user);
        $managerRows = $this->getJson('/api/v1/organizations/alpha/reports/branch-payments')->assertOk()->json('rows');
        $this->assertSame([$t->branch->id], array_column($managerRows, 'branch_id'));
    }

    public function test_channel_report_compares_conversion_and_revenue_across_channels(): void
    {
        $t = $this->tenant('alpha');
        $this->fakeAccount($t);
        $this->payOnline($this->booking($t, Channel::Web, 24), PaymentPurpose::Deposit, Channel::Web);
        $this->booking($t, Channel::TelegramBot, 25);
        app(BookingService::class)->cancel($this->booking($t, Channel::TelegramBot, 26));
        $this->payOnline($this->booking($t, Channel::TelegramMiniApp, 27), PaymentPurpose::Full, Channel::TelegramMiniApp);

        Sanctum::actingAs($t->owner->user);
        $channels = $this->getJson('/api/v1/organizations/alpha/reports/channels')->assertOk()->json('channels');

        $this->assertSame(['bookings' => 1, 'cancelled' => 0, 'paid_bookings' => 1, 'conversion_bps' => 10000, 'gross_minor' => 5_000_000, 'refunded_minor' => 0, 'revenue_minor' => 5_000_000], $channels['web']);
        $this->assertSame(['bookings' => 2, 'cancelled' => 1, 'paid_bookings' => 0, 'conversion_bps' => 0, 'gross_minor' => 0, 'refunded_minor' => 0, 'revenue_minor' => 0], $channels['telegram_bot']);
        $this->assertSame(15_000_000, $channels['telegram_mini_app']['revenue_minor']);
        $this->assertSame(0, $channels['mobile_app']['bookings']); // future channels are already part of the shape
    }

    private function payOnline($booking, PaymentPurpose $purpose, Channel $channel = Channel::Web): Payment
    {
        $payment = app(PaymentService::class)->initiateForBooking($booking, $purpose, $channel);
        $this->fakeGateway->setState($payment->provider_bill_id, PaymentState::Succeeded, feeMinor: 0);
        app(ReconciliationService::class)->reconcilePayment($payment);

        return $payment->refresh();
    }
}
