<?php

namespace App\Domain\Payments;

use App\Domain\Payments\Gateways\GatewayException;
use App\Domain\Payments\Gateways\GatewayRegistry;
use App\Domain\Payments\Models\Payment;
use App\Domain\Payments\Models\PaymentProviderAccount;
use App\Domain\Payments\Models\ReconciliationRun;
use Illuminate\Support\Str;

/**
 * Webhooks are the fast path; reconciliation is the safety net. It pulls the
 * provider's own record and applies it through the same PaymentService entry
 * point, so a lost webhook, a missed refund or a late fee all converge.
 */
class ReconciliationService
{
    public function __construct(private readonly GatewayRegistry $gateways, private readonly PaymentService $payments) {}

    /** Ask the provider about one payment. Returns the apply result, or "unreachable". */
    public function reconcilePayment(Payment $payment): string
    {
        if ($payment->provider_bill_id === null || ! $this->gateways->has($payment->provider)) {
            return 'noop';
        }
        try {
            $snapshot = $this->gateways->for($payment->provider)->fetchBill($payment->providerAccount, $payment->provider_bill_id);
        } catch (GatewayException) {
            return 'unreachable';
        }
        $result = $this->payments->applyProviderSnapshot($payment, $snapshot, 'reconciliation');
        $payment->refresh()->forceFill(['last_reconciled_at' => now()])->save();

        return $result;
    }

    /**
     * Walk the provider's transaction feed for one account, then re-check every
     * local payment that is still open. Provider transactions with no local
     * payment are recorded on the run for a human to look at.
     */
    public function reconcileAccount(PaymentProviderAccount $account, int $maxPages = 20): ReconciliationRun
    {
        $run = ReconciliationRun::create(['provider_account_id' => $account->id, 'started_at' => now()]);
        $gateway = $this->gateways->for($account->provider);
        $checked = $updated = 0;
        $unmatched = [];
        $cursor = null;

        for ($page = 0; $page < $maxPages; $page++) {
            $result = $gateway->listTransactions($account, $cursor);
            foreach ($result->items as $snapshot) {
                $checked++;
                $payment = $snapshot->externalReference !== null && Str::isUuid($snapshot->externalReference)
                    ? Payment::where('organization_id', $account->organization_id)->where('provider', $account->provider)
                        ->where('reference', $snapshot->externalReference)->first()
                    : null;

                if (! $payment) {
                    $unmatched[] = [
                        'provider_payment_id' => $snapshot->providerPaymentId,
                        'external_reference' => $snapshot->externalReference,
                        'state' => $snapshot->providerState,
                        'amount_minor' => $snapshot->amountMinor,
                    ];

                    continue;
                }
                if ($this->payments->applyProviderSnapshot($payment, $snapshot, 'reconciliation', "run:{$run->id}") === 'applied') {
                    $updated++;
                }
                $payment->refresh()->forceFill(['last_reconciled_at' => now()])->save();
            }
            if (($cursor = $result->nextCursor) === null) {
                break;
            }
        }

        Payment::where('provider_account_id', $account->id)
            ->whereIn('state', [PaymentState::Pending, PaymentState::Processing])
            ->whereNotNull('provider_bill_id')
            ->each(function (Payment $payment) use (&$checked, &$updated) {
                $checked++;
                if ($this->reconcilePayment($payment) === 'applied') {
                    $updated++;
                }
            });

        $run->update(['checked' => $checked, 'updated' => $updated, 'unmatched' => $unmatched, 'finished_at' => now()]);

        return $run;
    }
}
