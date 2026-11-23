<?php

namespace App\Domain\Payments;

use App\Domain\Booking\BookingService;
use App\Domain\Booking\BookingStatus;
use App\Domain\Booking\Models\Booking;
use App\Domain\Payments\Events\PaymentFailed;
use App\Domain\Payments\Events\PaymentSucceeded;
use App\Domain\Payments\Gateways\Data\CreateBillRequest;
use App\Domain\Payments\Gateways\Data\PaymentSnapshot;
use App\Domain\Payments\Gateways\GatewayException;
use App\Domain\Payments\Gateways\GatewayRegistry;
use App\Domain\Payments\Models\Commission;
use App\Domain\Payments\Models\Payment;
use App\Domain\Payments\Models\PaymentProviderAccount;
use App\Domain\Payments\Models\PaymentStateTransition;
use App\Domain\Payments\Models\Refund;
use App\Domain\Shared\Channel;
use App\Domain\Shared\DomainException;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * All payment state changes go through this class. Interfaces (web, bot,
 * Mini App) may start a payment or read one; only a verified provider
 * snapshot — from a webhook or from reconciliation — or an authorized staff
 * member recording an offline payment can make one "succeeded".
 */
class PaymentService
{
    /** Provider idempotency keys are honoured for 24h; stop retrying bill creation a little before that. */
    private const BILL_RETRY_WINDOW_HOURS = 23;

    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly LedgerService $ledger,
        private readonly BookingService $bookings,
    ) {}

    /**
     * Start (or resume) an online payment for a booking and return it with a checkout URL.
     * The URL may be missing if the provider was unreachable; recoverBills() fills it in later.
     */
    public function initiateForBooking(Booking $booking, PaymentPurpose $purpose, Channel $channel, ?string $returnUrl = null, ?int $amountMinor = null): Payment
    {
        if (! config('payments.customer_payments')) {
            throw new DomainException('payment.disabled', 'Online payment is not available. Pay at the visit.', 404);
        }
        if (in_array($booking->status, [BookingStatus::Cancelled, BookingStatus::Completed], true)) {
            throw new DomainException('payment.booking_closed', 'This booking is not open for payment.');
        }

        $booking->refresh();
        $netPaid = $booking->paid_minor - $booking->refunded_minor;
        $amount = match ($purpose) {
            PaymentPurpose::Full => $booking->outstandingMinor(),
            PaymentPurpose::Deposit => max(0, $booking->deposit_minor - $netPaid),
            PaymentPurpose::Partial => $amountMinor ?? 0,
        };
        if ($amount <= 0 || $amount > $booking->outstandingMinor()) {
            throw new DomainException('payment.invalid_amount', 'Nothing is due for this payment, or the amount exceeds what is owed.');
        }

        $account = PaymentProviderAccount::resolveFor($booking->organization_id, $booking->branch_id);
        if (! $account || ! $this->gateways->has($account->provider)) {
            throw new DomainException('payment.provider_not_configured', 'Online payment is not available for this branch.', 409);
        }

        // An abandoned checkout is resumed rather than duplicated; anything else still open is cancelled first.
        foreach ($this->openOnlinePayments($booking) as $open) {
            $reusable = $open->state === PaymentState::Pending && $open->purpose === $purpose && $open->amount_minor === $amount
                && $open->provider_bill_id !== null && ($open->expires_at === null || $open->expires_at->isFuture());
            if ($reusable) {
                return $open;
            }
            $this->cancel($open);
        }

        $payment = DB::transaction(function () use ($booking, $purpose, $channel, $returnUrl, $amount, $account) {
            Booking::whereKey($booking->id)->lockForUpdate()->first();
            if ($this->openOnlinePayments($booking)->isNotEmpty()) {
                throw new DomainException('payment.in_progress', 'Another payment for this booking is already in progress.', 409);
            }

            $payment = Payment::create([
                'organization_id' => $booking->organization_id,
                'branch_id' => $booking->branch_id,
                'booking_id' => $booking->id,
                'customer_id' => $booking->customer_id,
                'provider_account_id' => $account->id,
                'channel' => $channel,
                'provider' => $account->provider,
                'method' => PaymentMethod::Online,
                'purpose' => $purpose,
                'amount_minor' => $amount,
                'currency' => $booking->currency,
                'state' => PaymentState::Pending,
                'return_url' => $returnUrl,
            ]);
            $this->recordTransition($payment, null, PaymentState::Pending, 'api');

            return $payment;
        });

        return $this->issueBill($payment);
    }

    /**
     * Ask the provider for a bill. Safe to call repeatedly: the same idempotency
     * key and an identical body are sent every time, so a retry after a timeout
     * returns the bill that was (or was not) created the first time.
     */
    public function issueBill(Payment $payment): Payment
    {
        if ($payment->provider_bill_id !== null || $payment->state !== PaymentState::Pending) {
            return $payment;
        }

        $payment->increment('bill_attempts');
        $booking = $payment->booking;

        try {
            $bill = $this->gateways->for($payment->provider)->createBill($payment->providerAccount, new CreateBillRequest(
                amountMinor: $payment->amount_minor,
                currency: $payment->currency,
                title: $booking?->service?->name ?? 'Payment',
                externalReference: $payment->reference,
                idempotencyKey: $payment->idempotency_key,
                returnUrl: $payment->return_url,
            ));
        } catch (GatewayException $e) {
            if ($e->retryable || $e->outcomeUnknown) {
                Log::warning('payment.bill_deferred', ['payment' => $payment->reference, 'code' => $e->providerCode, 'request_id' => $e->requestId]);

                return $payment; // stays pending without a URL; recoverBills() retries
            }
            $this->fail($payment, 'bill_rejected:'.($e->providerCode ?? 'unknown'));

            return $payment->refresh();
        }

        $payment->update([
            'provider_bill_id' => $bill->providerBillId,
            'payment_url' => $bill->paymentUrl,
            'expires_at' => $bill->expiresAt,
            'provider_state' => $bill->providerState,
        ]);

        return $payment;
    }

    /** Scheduled: retry bill creation for payments left without a bill by a provider outage. */
    public function recoverBills(): int
    {
        $recovered = 0;
        Payment::where('state', PaymentState::Pending)->where('method', PaymentMethod::Online)->whereNull('provider_bill_id')
            ->each(function (Payment $payment) use (&$recovered) {
                if ($payment->created_at->lt(now()->subHours(self::BILL_RETRY_WINDOW_HOURS))) {
                    // Past the provider's idempotency window a retry could create a second bill.
                    $this->fail($payment, 'bill_creation_timed_out', review: 'A bill may exist at the provider; check the provider dashboard.');

                    return;
                }
                if ($this->issueBill($payment)->provider_bill_id !== null) {
                    $recovered++;
                }
            });

        return $recovered;
    }

    /** Record money taken outside the provider (cash, terminal, transfer). Staff only. */
    public function recordOffline(Booking $booking, int $amountMinor, PaymentMethod $method, User $actor, Channel $channel = Channel::Web): Payment
    {
        $this->authorizeStaff($actor, $booking->organization_id, $booking->branch_id);
        if (! $method->isOffline()) {
            throw new DomainException('payment.invalid_method', 'Use an offline payment method.');
        }
        if ($amountMinor <= 0 || $amountMinor > $booking->refresh()->outstandingMinor()) {
            throw new DomainException('payment.invalid_amount', 'Amount must be positive and not exceed what is owed.');
        }

        return DB::transaction(function () use ($booking, $amountMinor, $method, $actor, $channel) {
            $payment = Payment::create([
                'organization_id' => $booking->organization_id,
                'branch_id' => $booking->branch_id,
                'booking_id' => $booking->id,
                'customer_id' => $booking->customer_id,
                'channel' => $channel,
                'provider' => 'offline',
                'method' => $method,
                'purpose' => $amountMinor === $booking->outstandingMinor() ? PaymentPurpose::Full : PaymentPurpose::Partial,
                'amount_minor' => $amountMinor,
                'currency' => $booking->currency,
                'state' => PaymentState::Pending,
                'provider_fee_minor' => 0,
                'recorded_by_user_id' => $actor->id,
            ]);
            $this->recordTransition($payment, null, PaymentState::Pending, 'staff', actor: $actor);
            $this->applyLocked($payment, new PaymentSnapshot(PaymentState::Succeeded, null, amountMinor: $amountMinor), 'staff', null, $actor);

            return $payment->refresh();
        });
    }

    /**
     * Apply what a provider reports. This is the one path that can mark an
     * online payment paid, and it is safe against duplicates, replays and
     * out-of-order deliveries.
     *
     * @return string applied | noop | stale | rejected_environment | rejected_amount
     */
    public function applyProviderSnapshot(Payment $payment, PaymentSnapshot $snapshot, string $source, ?string $sourceReference = null): string
    {
        return DB::transaction(function () use ($payment, $snapshot, $source, $sourceReference) {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->first();

            return $this->applyLocked($locked, $snapshot, $source, $sourceReference);
        });
    }

    public function cancel(Payment $payment, ?User $actor = null): Payment
    {
        if (! $payment->state->isOpen()) {
            return $payment;
        }

        if ($payment->provider_bill_id !== null) {
            $gateway = $this->gateways->for($payment->provider);
            try {
                $gateway->cancelBill($payment->providerAccount, $payment->provider_bill_id, 'cancel-'.$payment->reference);
            } catch (GatewayException $e) {
                if ($e->providerCode === 'resource.state_invalid') {
                    // Already paid or being paid: take the provider's word for the real state.
                    $this->applyProviderSnapshot($payment, $gateway->fetchBill($payment->providerAccount, $payment->provider_bill_id), 'reconciliation');
                }
                throw new DomainException('payment.in_progress', 'This payment can no longer be cancelled.', 409);
            }
        }

        $this->applyProviderSnapshot($payment, new PaymentSnapshot(PaymentState::Canceled, $payment->provider_state), $actor ? 'staff' : 'system');

        return $payment->refresh();
    }

    /**
     * Refund all or part of a captured payment. Offline payments are refunded
     * immediately. For a provider without a refund API the request is recorded
     * as manual_required: staff issue it at the provider, and the amounts move
     * only when the provider reports the refund.
     */
    public function refund(Payment $payment, int $amountMinor, User $actor, ?string $reason = null): Refund
    {
        $this->authorizeStaff($actor, $payment->organization_id, $payment->branch_id, [Role::Owner, Role::Manager]);

        return DB::transaction(function () use ($payment, $amountMinor, $actor, $reason) {
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->first();
            $refundable = $payment->amount_minor - $payment->refunded_minor;
            if (! in_array($payment->state, [PaymentState::Succeeded, PaymentState::PartiallyRefunded], true) || $amountMinor <= 0 || $amountMinor > $refundable) {
                throw new DomainException('refund.invalid', 'This amount cannot be refunded for this payment.');
            }

            $offline = $payment->method->isOffline();
            $refund = Refund::create([
                'organization_id' => $payment->organization_id,
                'payment_id' => $payment->id,
                'amount_minor' => $amountMinor,
                'status' => $offline ? 'succeeded' : 'manual_required',
                'reason' => $reason,
                'requested_by_user_id' => $actor->id,
            ]);

            if ($offline) {
                $total = $payment->refunded_minor + $amountMinor;
                $this->applyLocked($payment, new PaymentSnapshot(
                    $total === $payment->amount_minor ? PaymentState::Refunded : PaymentState::PartiallyRefunded,
                    null, refundedMinor: $total,
                ), 'staff', $refund->reference, $actor);
            }

            return $refund;
        });
    }

    /** Scheduled: close out checkouts whose bill has lapsed, asking the provider first. */
    public function expireStale(): int
    {
        $expired = 0;
        Payment::where('state', PaymentState::Pending)->where('method', PaymentMethod::Online)
            ->whereNotNull('provider_bill_id')->where('expires_at', '<', now())
            ->each(function (Payment $payment) use (&$expired) {
                try {
                    // A bill can be expired and paid at the same time, so never expire on the clock alone.
                    $snapshot = $this->gateways->for($payment->provider)->fetchBill($payment->providerAccount, $payment->provider_bill_id);
                } catch (GatewayException) {
                    return; // try again on the next run
                }
                $this->applyProviderSnapshot($payment, $snapshot, 'reconciliation');
                if ($payment->refresh()->state === PaymentState::Expired) {
                    $expired++;
                }
            });

        return $expired;
    }

    private function applyLocked(Payment $payment, PaymentSnapshot $s, string $source, ?string $sourceReference, ?User $actor = null): string
    {
        if ($s->livemode === false && $payment->providerAccount?->mode === 'live') {
            return 'rejected_environment'; // a test payment must never settle a live booking
        }
        if ($s->sequence !== null && $payment->last_provider_sequence !== null && $s->sequence <= $payment->last_provider_sequence) {
            return 'stale';
        }
        if ($s->amountMinor !== null && $s->amountMinor !== $payment->amount_minor) {
            $payment->update(['requires_review' => true, 'review_reason' => 'amount_mismatch']);

            return 'rejected_amount';
        }

        $from = $payment->state;
        $to = $s->outcomeUnknown ? null : $s->state;
        $refunded = max($payment->refunded_minor, $s->refundedMinor ?? 0);
        if ($to === PaymentState::Refunded) {
            $refunded = $payment->amount_minor;
        }

        $stateChanges = $to !== null && $to !== $from;
        if ($stateChanges && ! $from->canTransitionTo($to)) {
            return 'stale'; // e.g. "processing" delivered after "succeeded"
        }

        $payment->fill(array_filter([
            'provider_payment_id' => $s->providerPaymentId,
            'provider_state' => $s->providerState,
            'livemode' => $s->livemode,
            'last_provider_sequence' => $s->sequence,
            'provider_fee_minor' => $s->feeMinor,
            'provider_net_minor' => $s->netMinor,
        ], fn ($v) => $v !== null));

        if ($stateChanges) {
            $payment->state = $to;
            if ($to === PaymentState::Failed) {
                $payment->failure_reason = $s->failureReason;
            }
            if ($to->hasCaptured() && $payment->succeeded_at === null) {
                $payment->succeeded_at = $s->succeededAt ?? now();
                // The platform earns its fee on what it processes: online payments. Cash and terminal
                // payments taken at the desk never pass through it, so they carry none.
                $payment->platform_fee_minor = $payment->method->isOffline()
                    ? 0
                    : intdiv($payment->amount_minor * $payment->organization->platform_fee_bps, 10000);
                $lateSuccess = in_array($from, [PaymentState::Failed, PaymentState::Canceled, PaymentState::Expired], true);
                if ($lateSuccess || $payment->booking?->status === BookingStatus::Cancelled) {
                    $payment->requires_review = true;
                    $payment->review_reason = $lateSuccess ? 'paid_after_'.$from->value : 'paid_for_cancelled_booking';
                }
            }
        }
        if ($payment->succeeded_at !== null) {
            $payment->refunded_minor = $refunded;
        }

        if (! $payment->isDirty()) {
            return 'noop';
        }
        $firstCapture = $payment->isDirty('succeeded_at');
        $refundGrew = $payment->isDirty('refunded_minor');
        $payment->save();

        if ($stateChanges) {
            $this->recordTransition($payment, $from, $to, $source, $sourceReference, $actor, array_filter([
                'sequence' => $s->sequence, 'refunded_minor' => $s->refundedMinor, 'fee_minor' => $s->feeMinor,
            ], fn ($v) => $v !== null));
        }

        $this->ledger->sync($payment);

        if ($payment->booking_id !== null) {
            $this->bookings->syncPaymentTotals($payment->booking);
            if ($firstCapture) {
                $this->accrueCommission($payment);
            }
        }
        if ($refundGrew) {
            Refund::where('payment_id', $payment->id)->where('status', 'manual_required')
                ->where('amount_minor', '<=', $payment->refunded_minor)->update(['status' => 'succeeded']);
            // Commission is earned on money the business keeps, so it shrinks with a refund.
            Commission::where('payment_id', $payment->id)->get()->each(function (Commission $commission) use ($payment) {
                $base = $payment->amount_minor - $payment->refunded_minor;
                $commission->update(['base_minor' => $base, 'amount_minor' => intdiv($base * $commission->bps, 10000)]);
            });
        }

        if ($firstCapture) {
            PaymentSucceeded::dispatch($payment);
        } elseif ($stateChanges && $to === PaymentState::Failed) {
            PaymentFailed::dispatch($payment);
        }

        return 'applied';
    }

    private function fail(Payment $payment, string $reason, ?string $review = null): void
    {
        DB::transaction(function () use ($payment, $reason, $review) {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->first();
            if ($review !== null) {
                $locked->requires_review = true;
                $locked->review_reason = $review;
            }
            $this->applyLocked($locked, new PaymentSnapshot(PaymentState::Failed, null, failureReason: $reason), 'system', null);
        });
    }

    private function accrueCommission(Payment $payment): void
    {
        $employee = $payment->booking->employee;
        if ($employee && $employee->commission_bps > 0) {
            Commission::firstOrCreate(['payment_id' => $payment->id], [
                'organization_id' => $payment->organization_id,
                'membership_id' => $employee->id,
                'booking_id' => $payment->booking_id,
                'base_minor' => $payment->amount_minor,
                'bps' => $employee->commission_bps,
                'amount_minor' => intdiv($payment->amount_minor * $employee->commission_bps, 10000),
            ]);
        }
    }

    private function openOnlinePayments(Booking $booking)
    {
        return $booking->payments()->where('method', PaymentMethod::Online)
            ->whereIn('state', [PaymentState::Pending, PaymentState::Processing])->get();
    }

    /** @param list<Role>|null $roles */
    private function authorizeStaff(User $actor, int $organizationId, int $branchId, ?array $roles = null): void
    {
        $membership = Membership::where('organization_id', $organizationId)->where('user_id', $actor->id)->where('is_active', true)->first();
        $allowed = $membership
            && ($roles === null || in_array($membership->role, $roles, true))
            && ($membership->branch_id === null || $membership->branch_id === $branchId);

        if (! $allowed) {
            throw new DomainException('payment.forbidden', 'You are not allowed to perform this payment operation.', 403);
        }
    }

    /** @param array<string, mixed> $meta */
    private function recordTransition(Payment $payment, ?PaymentState $from, PaymentState $to, string $source, ?string $reference = null, ?User $actor = null, array $meta = []): void
    {
        PaymentStateTransition::create([
            'payment_id' => $payment->id,
            'organization_id' => $payment->organization_id,
            'from_state' => $from?->value,
            'to_state' => $to->value,
            'provider_state' => $payment->provider_state,
            'source' => $source,
            'source_reference' => $reference,
            'actor_user_id' => $actor?->id,
            'meta' => $meta ?: null,
        ]);
    }
}
