<?php

namespace App\Domain\Tenancy;

use App\Domain\Payments\Gateways\Data\CreateBillRequest;
use App\Domain\Payments\Gateways\Data\PaymentSnapshot;
use App\Domain\Payments\Gateways\GatewayException;
use App\Domain\Payments\Gateways\GatewayRegistry;
use App\Domain\Payments\Models\PaymentProviderAccount;
use App\Domain\Payments\PaymentState;
use App\Domain\Shared\DomainException;
use App\Domain\Shared\Money;
use App\Domain\Tenancy\Models\Organization;
use App\Domain\Tenancy\Models\SubscriptionInvoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A business pays its subscription online. The money goes to the platform's
 * own provider account, not to any tenant's. As with customer payments, a
 * browser coming back from checkout proves nothing: the paid period is only
 * extended when the provider itself says the invoice is paid, by webhook or
 * when we ask it.
 */
class SubscriptionCheckout
{
    public function __construct(private readonly GatewayRegistry $gateways, private readonly SubscriptionService $subscriptions) {}

    /** True when the platform has a provider account to receive subscription money. */
    public function available(): bool
    {
        return $this->account() !== null;
    }

    /** Start (or resume) paying for a number of months. Returns an invoice with a checkout address. */
    public function start(Organization $org, int $months, User $requestedBy, ?string $returnUrl = null): SubscriptionInvoice
    {
        $account = $this->account() ?? throw new DomainException('subscription.online_unavailable', 'Online payment for the subscription is not set up. Contact Broner to pay.');
        if ($org->billing_plan !== SubscriptionService::PAID) {
            throw new DomainException('subscription.not_paid_plan', 'This business is on the free plan. There is nothing to pay.');
        }
        $amount = $org->billing_price_minor * $months;

        // The same open invoice is handed back rather than billing twice for one click-happy minute.
        $open = SubscriptionInvoice::where('organization_id', $org->id)->where('state', 'pending')->where('months', $months)
            ->where('amount_minor', $amount)->whereNotNull('payment_url')->where('expires_at', '>', now())->latest('id')->first();
        if ($open) {
            return $open;
        }

        $invoice = SubscriptionInvoice::create([
            'organization_id' => $org->id,
            'amount_minor' => $amount,
            'currency' => $org->currency,
            'months' => $months,
            'provider' => $account->provider,
            'requested_by_user_id' => $requestedBy->id,
        ]);

        try {
            $bill = $this->gateways->for($account->provider)->createBill($account, new CreateBillRequest(
                amountMinor: $amount,
                currency: $org->currency,
                title: "Broner: {$org->name}, {$months} mo",
                externalReference: $invoice->reference,
                idempotencyKey: 'sub-'.$invoice->reference,
                returnUrl: $returnUrl,
            ));
        } catch (GatewayException $e) {
            Log::warning('subscription.bill_failed', ['invoice' => $invoice->reference, 'code' => $e->providerCode]);
            $invoice->update(['state' => 'failed', 'review_reason' => 'bill_not_created']);

            throw new DomainException('subscription.provider_unavailable', 'The payment provider did not answer. Try again in a minute.', 503);
        }

        $invoice->update(['provider_bill_id' => $bill->providerBillId, 'payment_url' => $bill->paymentUrl, 'expires_at' => $bill->expiresAt]);

        return $invoice;
    }

    /** Ask the provider about every invoice still open, for one business or for all. Returns how many became paid. */
    public function reconcile(?Organization $org = null): int
    {
        $account = $this->account();
        if (! $account) {
            return 0;
        }
        $paid = 0;

        SubscriptionInvoice::where('state', 'pending')->whereNotNull('provider_bill_id')->where('provider', $account->provider)
            ->when($org, fn ($q) => $q->where('organization_id', $org->id))
            ->each(function (SubscriptionInvoice $invoice) use ($account, &$paid) {
                try {
                    $snapshot = $this->gateways->for($account->provider)->fetchBill($account, $invoice->provider_bill_id);
                } catch (GatewayException) {
                    return; // ask again next time
                }
                $paid += (int) ($this->apply($invoice, $snapshot) === 'paid');
                // Asked just now and still unpaid past its expiry: close it. A late payment would still be applied.
                SubscriptionInvoice::whereKey($invoice->id)->where('state', 'pending')->where('expires_at', '<', now())->update(['state' => 'expired']);
            });

        return $paid;
    }

    /**
     * Apply what the provider reports. Safe to call any number of times and in
     * any order: an invoice that is paid stays paid and extends the period once.
     *
     * @return string paid | closed | noop | review
     */
    public function apply(SubscriptionInvoice $invoice, PaymentSnapshot $snapshot): string
    {
        return DB::transaction(function () use ($invoice, $snapshot) {
            $invoice = SubscriptionInvoice::whereKey($invoice->id)->lockForUpdate()->first();
            if ($invoice->state === 'paid' || $snapshot->state === null || $snapshot->outcomeUnknown) {
                return 'noop';
            }

            if (! $snapshot->state->hasCaptured()) {
                $closed = match ($snapshot->state) {
                    PaymentState::Failed => 'failed',
                    PaymentState::Canceled => 'canceled',
                    PaymentState::Expired => 'expired',
                    default => null,
                };
                if ($closed && $invoice->state === 'pending') {
                    $invoice->update(['state' => $closed]);

                    return 'closed';
                }

                return 'noop';
            }

            // Money that does not match what was asked for is never turned into paid months automatically.
            $account = $this->account();
            $wrongAmount = $snapshot->amountMinor !== null && $snapshot->amountMinor !== $invoice->amount_minor;
            $testMoney = $snapshot->livemode === false && $account?->mode === 'live';
            if ($wrongAmount || $testMoney) {
                $invoice->update(['review_reason' => $wrongAmount ? 'amount_mismatch' : 'test_payment_on_live_account']);
                Log::warning('subscription.payment_needs_review', ['invoice' => $invoice->reference, 'reason' => $invoice->review_reason]);

                return 'review';
            }

            $org = $invoice->organization;
            if ($org->billing_plan !== SubscriptionService::PAID) {
                // Paid for a plan the operator has since made free: keep the record, extend nothing.
                $invoice->update(['state' => 'paid', 'paid_at' => $snapshot->succeededAt ?? now(), 'review_reason' => 'paid_on_free_plan']);

                return 'review';
            }

            $payment = $this->subscriptions->recordPayment($org, $invoice->amount_minor, $invoice->months, 'online',
                User::findOrFail($invoice->requested_by_user_id), 'Online · '.Money::format($invoice->amount_minor, $invoice->currency).' · '.$invoice->reference);
            $invoice->update(['state' => 'paid', 'paid_at' => $snapshot->succeededAt ?? now(), 'subscription_payment_id' => $payment->id, 'review_reason' => null]);

            return 'paid';
        });
    }

    /**
     * The platform's own account with the provider, from the environment. Built
     * in memory: it belongs to no tenant and is never stored among theirs.
     */
    public function account(): ?PaymentProviderAccount
    {
        $provider = (string) config('billing.provider');
        if ($provider === '' || ! $this->gateways->has($provider) || blank(config('billing.webhook_secret'))) {
            return null;
        }
        if ($provider === 'tezcheck' && blank(config('billing.api_key'))) {
            return null;
        }

        return new PaymentProviderAccount([
            'provider' => $provider,
            'mode' => config('billing.mode'),
            'credentials' => [
                'api_key' => config('billing.api_key'),
                'webhook_secrets' => [config('billing.webhook_secret')],
                'webhook_secret' => config('billing.webhook_secret'),
            ],
            'cash_desk_code' => config('billing.cash_desk_code'),
            'sign_requests' => false,
            'is_active' => true,
        ]);
    }
}
