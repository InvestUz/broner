<?php

namespace App\Http\Controllers\Webhooks;

use App\Domain\Payments\Gateways\GatewayRegistry;
use App\Domain\Payments\Gateways\InvalidWebhookException;
use App\Domain\Payments\Models\PaymentProviderAccount;
use App\Domain\Payments\WebhookProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PaymentWebhookController
{
    public function __invoke(Request $request, string $provider, string $accountPublicId, WebhookProcessor $processor, GatewayRegistry $gateways): JsonResponse
    {
        $account = PaymentProviderAccount::where('public_id', $accountPublicId)->where('provider', $provider)->where('is_active', true)->first();
        if (! $account || ! $gateways->has($provider)) {
            return response()->json(['error' => ['code' => 'webhook.unknown_endpoint']], 404);
        }

        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower($name)] = (string) ($values[0] ?? '');
        }

        try {
            // getContent() is the exact byte string the provider signed.
            $result = $processor->handle($account, $request->getContent(), $headers);
        } catch (InvalidWebhookException $e) {
            Log::warning('payment.webhook_rejected', ['provider' => $provider, 'account' => $accountPublicId, 'reason' => $e->getMessage()]);

            return response()->json(['error' => ['code' => 'webhook.invalid_signature']], 401);
        }

        // Everything authenticated is acknowledged, including duplicates and stale events,
        // so the provider does not keep retrying something we have already dealt with.
        return response()->json(['received' => true, 'result' => $result]);
    }
}
