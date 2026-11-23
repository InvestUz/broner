<?php

namespace App\Http\Controllers\Webhooks;

use App\Domain\Payments\Gateways\GatewayRegistry;
use App\Domain\Payments\Gateways\InvalidWebhookException;
use App\Domain\Tenancy\Models\SubscriptionInvoice;
use App\Domain\Tenancy\SubscriptionCheckout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Notices from the platform's own payment provider about subscription
 * invoices. Authenticated by the provider's signature over the raw body,
 * exactly as tenant payment webhooks are.
 */
class PlatformPaymentWebhookController
{
    public function __invoke(Request $request, SubscriptionCheckout $checkout, GatewayRegistry $gateways): JsonResponse
    {
        $account = $checkout->account();
        if (! $account) {
            return response()->json(['error' => ['code' => 'webhook.unknown_endpoint']], 404);
        }

        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower($name)] = (string) ($values[0] ?? '');
        }

        try {
            $event = $gateways->for($account->provider)->parseWebhook($account, $request->getContent(), $headers);
        } catch (InvalidWebhookException $e) {
            Log::warning('subscription.webhook_rejected', ['reason' => $e->getMessage()]);

            return response()->json(['error' => ['code' => 'webhook.invalid_signature']], 401);
        }

        $invoice = SubscriptionInvoice::where('provider', $account->provider)
            ->where(fn ($q) => $q->where('provider_bill_id', $event->snapshot->providerBillId)->orWhere('reference', $event->snapshot->externalReference))
            ->first();

        // Authenticated notices are always acknowledged, so the provider stops retrying ones we cannot use.
        return response()->json(['received' => true, 'result' => $invoice ? $checkout->apply($invoice, $event->snapshot) : 'unmatched']);
    }
}
