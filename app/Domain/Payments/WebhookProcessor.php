<?php

namespace App\Domain\Payments;

use App\Domain\Payments\Gateways\GatewayRegistry;
use App\Domain\Payments\Models\Payment;
use App\Domain\Payments\Models\PaymentProviderAccount;
use App\Domain\Payments\Models\PaymentWebhookEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WebhookProcessor
{
    public function __construct(private readonly GatewayRegistry $gateways, private readonly PaymentService $payments) {}

    /**
     * Verify, de-duplicate and apply one webhook delivery.
     *
     * The event row and the payment change commit together: if applying fails
     * the row is rolled back too, so the provider's retry is processed rather
     * than mistaken for a duplicate.
     *
     * @param  array<string, string>  $headers  lower-cased
     * @return string duplicate | unmatched | applied | noop | stale | rejected_environment | rejected_amount
     *
     * @throws Gateways\InvalidWebhookException
     */
    public function handle(PaymentProviderAccount $account, string $rawBody, array $headers): string
    {
        $event = $this->gateways->for($account->provider)->parseWebhook($account, $rawBody, $headers);

        try {
            return DB::transaction(function () use ($account, $event) {
                $row = PaymentWebhookEvent::create([
                    'provider' => $account->provider,
                    'provider_account_id' => $account->id,
                    'event_id' => $event->eventId,
                    'delivery_id' => $event->deliveryId,
                    'type' => $event->type,
                    'payload' => $event->payload,
                    'status' => 'unmatched',
                    'received_at' => now(),
                ]);

                // The payment is looked up inside the account's own organization only:
                // a valid signature from tenant A can never move tenant B's payment.
                $snapshot = $event->snapshot;
                $payment = Payment::where('organization_id', $account->organization_id)
                    ->where('provider', $account->provider)
                    ->where(function ($q) use ($snapshot) {
                        $q->whereRaw('1 = 0');
                        if ($snapshot->providerBillId !== null) {
                            $q->orWhere('provider_bill_id', $snapshot->providerBillId);
                        }
                        if ($snapshot->externalReference !== null && Str::isUuid($snapshot->externalReference)) {
                            $q->orWhere('reference', $snapshot->externalReference);
                        }
                    })->first();

                if (! $payment) {
                    return 'unmatched';
                }

                $result = $this->payments->applyProviderSnapshot($payment, $snapshot, 'webhook', $event->eventId);
                $row->update(['status' => $result, 'payment_id' => $payment->id]);

                return $result;
            });
        } catch (UniqueConstraintViolationException) {
            return 'duplicate';
        }
    }
}
