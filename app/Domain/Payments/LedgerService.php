<?php

namespace App\Domain\Payments;

use App\Domain\Payments\Models\LedgerEntry;
use App\Domain\Payments\Models\Payment;
use Illuminate\Support\Str;

/**
 * Append-only double-entry ledger.
 *
 * For each captured payment the ledger should show, cumulatively:
 *
 *   debit  clearing account (provider_clearing or cash_drawer)  gross - provider fee - returned
 *   debit  provider_fees                                        provider fee
 *   credit platform_fees                                        platform fee
 *   credit merchant_revenue                                     gross - platform fee - returned
 *
 * where "returned" is the refunded amount, or the whole amount after a
 * chargeback. sync() compares that target with what is already posted and
 * appends only the difference, so calling it twice posts nothing the second
 * time, and a fee learned later becomes an adjustment rather than an edit.
 */
class LedgerService
{
    public function sync(Payment $payment): void
    {
        if ($payment->succeeded_at === null) {
            return;
        }

        $gross = $payment->amount_minor;
        $fee = $payment->provider_fee_minor ?? 0;
        $platform = $payment->platform_fee_minor;
        $returned = $payment->state === PaymentState::ChargedBack ? $gross : $payment->refunded_minor;
        $clearing = $payment->method->isOffline() ? 'cash_drawer' : 'provider_clearing';

        // Signed target balances: positive = debit, negative = credit. They sum to zero.
        $target = [
            $clearing => $gross - $fee - $returned,
            'provider_fees' => $fee,
            'platform_fees' => -$platform,
            'merchant_revenue' => -($gross - $platform - $returned),
        ];

        $posted = LedgerEntry::where('payment_id', $payment->id)
            ->selectRaw('account, sum(debit_minor) as d, sum(credit_minor) as c')
            ->groupBy('account')->get()
            ->mapWithKeys(fn ($row) => [$row->account => (int) $row->d - (int) $row->c]);

        $deltas = [];
        foreach ($target as $account => $balance) {
            $delta = $balance - ($posted[$account] ?? 0);
            if ($delta !== 0) {
                $deltas[$account] = $delta;
            }
        }
        if ($deltas === []) {
            return;
        }

        $type = match (true) {
            $posted->isEmpty() => 'payment_captured',
            ! isset($deltas['merchant_revenue']) => 'fee_adjustment',
            $payment->state === PaymentState::ChargedBack => 'chargeback',
            default => 'refund',
        };

        $transactionId = (string) Str::uuid();
        foreach ($deltas as $account => $delta) {
            LedgerEntry::create([
                'transaction_id' => $transactionId,
                'organization_id' => $payment->organization_id,
                'branch_id' => $payment->branch_id,
                'payment_id' => $payment->id,
                'type' => $type,
                'account' => $account,
                'debit_minor' => max($delta, 0),
                'credit_minor' => max(-$delta, 0),
                'currency' => $payment->currency,
            ]);
        }
    }
}
