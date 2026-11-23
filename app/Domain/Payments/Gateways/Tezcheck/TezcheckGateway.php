<?php

namespace App\Domain\Payments\Gateways\Tezcheck;

use App\Domain\Payments\Gateways\Data\BillResult;
use App\Domain\Payments\Gateways\Data\CreateBillRequest;
use App\Domain\Payments\Gateways\Data\PaymentSnapshot;
use App\Domain\Payments\Gateways\Data\TransactionPage;
use App\Domain\Payments\Gateways\Data\WebhookEvent;
use App\Domain\Payments\Gateways\GatewayException;
use App\Domain\Payments\Gateways\InvalidWebhookException;
use App\Domain\Payments\Gateways\PaymentGateway;
use App\Domain\Payments\Models\PaymentProviderAccount;
use App\Domain\Payments\PaymentState;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * TEZCHECK merchant API v1 adapter, written against https://tezcheck.uz/api-docs
 * as read on 2026-11-19. Everything provider-specific lives in this class.
 *
 * Account credentials: api_key, webhook_secrets (list; several during rotation).
 * Not verified against a live merchant account yet — see docs/api/payment-provider-contracts.md.
 */
class TezcheckGateway implements PaymentGateway
{
    public const CODE = 'tezcheck';

    public function __construct(
        private readonly string $baseUrl,
        private readonly int $timeoutSeconds = 10,
        private readonly int $webhookToleranceSeconds = 300,
    ) {}

    public function code(): string
    {
        return self::CODE;
    }

    /** The documented merchant API has refund states but no refund endpoint. */
    public function supportsRefundApi(): bool
    {
        return false;
    }

    public function createBill(PaymentProviderAccount $account, CreateBillRequest $request): BillResult
    {
        if ($request->currency !== 'UZS') {
            throw new GatewayException('TEZCHECK accepts UZS only.', 'payment.currency_unsupported');
        }

        $data = $this->call($account, 'POST', '/bills', array_filter([
            'amount_minor' => $request->amountMinor,
            'title' => mb_substr($request->title, 0, 191),
            'description' => $request->description,
            'external_reference' => $request->externalReference,
            'return_url' => $request->returnUrl,
        ], fn ($v) => $v !== null), $request->idempotencyKey);

        return $this->billResult($data);
    }

    public function fetchBill(PaymentProviderAccount $account, string $providerBillId): PaymentSnapshot
    {
        // The docs define bill retrieval as POST /bills/{bill}, not GET.
        $data = $this->call($account, 'POST', '/bills/'.rawurlencode($providerBillId));
        $bill = $data['bill'] ?? [];
        $payment = $data['payment'] ?? null;

        if (is_array($payment)) {
            return $this->snapshot($payment + [
                'bill_id' => $bill['id'] ?? $providerBillId,
                'external_reference' => $bill['external_reference'] ?? null,
            ]);
        }

        // No payment attempt yet: derive the state from the bill alone.
        $state = match (true) {
            ($bill['paid'] ?? false) === true => PaymentState::Succeeded,
            in_array($bill['state'] ?? null, ['draft', 'active', 'paused'], true) => PaymentState::Pending,
            ($bill['state'] ?? null) === 'expired' => PaymentState::Expired,
            ($bill['state'] ?? null) === 'revoked' => PaymentState::Canceled,
            default => null,
        };

        return new PaymentSnapshot(
            state: $state,
            providerState: isset($bill['state']) ? 'bill:'.$bill['state'] : null,
            providerBillId: $bill['id'] ?? $providerBillId,
            externalReference: $bill['external_reference'] ?? null,
            amountMinor: $bill['amount_minor'] ?? null,
            livemode: $bill['livemode'] ?? null,
        );
    }

    public function cancelBill(PaymentProviderAccount $account, string $providerBillId, string $idempotencyKey, ?string $reason = null): void
    {
        $this->call($account, 'POST', '/bills/'.rawurlencode($providerBillId).'/cancel', array_filter(['reason' => $reason]), $idempotencyKey);
    }

    public function reissueBill(PaymentProviderAccount $account, string $providerBillId, string $idempotencyKey): BillResult
    {
        return $this->billResult($this->call($account, 'POST', '/bills/'.rawurlencode($providerBillId).'/reissue', [], $idempotencyKey));
    }

    public function listTransactions(PaymentProviderAccount $account, ?string $cursor = null, int $limit = 100): TransactionPage
    {
        $response = $this->call($account, 'POST', '/transactions', array_filter(['limit' => min($limit, 200), 'cursor' => $cursor]), null, true);

        return new TransactionPage(
            array_map(fn (array $item) => $this->snapshot($item), $response['data'] ?? []),
            $response['meta']['next_cursor'] ?? null,
        );
    }

    public function parseWebhook(PaymentProviderAccount $account, string $rawBody, array $headers): WebhookEvent
    {
        $timestamp = $headers['x-checkout-timestamp'] ?? '';
        $delivery = $headers['x-checkout-delivery'] ?? '';
        $signatures = $headers['x-checkout-signature'] ?? '';

        if ($timestamp === '' || $delivery === '' || $signatures === '' || ! ctype_digit($timestamp)) {
            throw new InvalidWebhookException('Missing or malformed signature headers.');
        }
        if (abs(time() - (int) $timestamp) > $this->webhookToleranceSeconds) {
            throw new InvalidWebhookException('Timestamp outside the accepted window.');
        }

        $secrets = array_filter((array) ($account->credentials['webhook_secrets'] ?? []));
        if ($secrets === []) {
            throw new InvalidWebhookException('No webhook secret configured for this account.');
        }

        $valid = false;
        foreach ($secrets as $secret) {
            $expected = hash_hmac('sha256', "{$timestamp}.{$delivery}.{$rawBody}", $secret);
            // The header may carry several comma-separated v1= values during secret rotation.
            foreach (explode(',', $signatures) as $candidate) {
                $candidate = trim($candidate);
                if (str_starts_with($candidate, 'v1=') && hash_equals($expected, substr($candidate, 3))) {
                    $valid = true;
                }
            }
        }
        if (! $valid) {
            throw new InvalidWebhookException('Signature mismatch.');
        }

        $body = json_decode($rawBody, true);
        if (! is_array($body) || ! is_string($body['id'] ?? null) || ! is_array($body['data'] ?? null)) {
            throw new InvalidWebhookException('Unreadable event body.');
        }

        $data = $body['data'];

        return new WebhookEvent(
            eventId: $body['id'], // body id, not the header: replays get new headers
            deliveryId: $delivery,
            type: (string) ($body['type'] ?? 'unknown'),
            snapshot: $this->snapshot([
                'id' => $data['payment_id'] ?? null,
                'livemode' => isset($data['environment']) ? $data['environment'] === 'live' : null,
            ] + $data),
            payload: $body,
        );
    }

    /** @param array<string, mixed> $p a payment object from /bills/{bill}, /transactions or a webhook's data */
    private function snapshot(array $p): PaymentSnapshot
    {
        $providerState = is_string($p['state'] ?? null) ? $p['state'] : null;
        $problem = is_array($p['problem'] ?? null) ? $p['problem'] : null;

        $state = match ($providerState) {
            'draft', 'open' => PaymentState::Pending,
            'requires_action', 'processing' => PaymentState::Processing,
            null => null,
            default => PaymentState::tryFrom($providerState), // remaining names match ours one to one
        };

        return new PaymentSnapshot(
            state: $state,
            providerState: $providerState,
            providerBillId: $p['bill_id'] ?? null,
            providerPaymentId: $p['id'] ?? null,
            externalReference: $p['external_reference'] ?? null,
            amountMinor: $p['amount_minor'] ?? null,
            feeMinor: $p['fee_minor'] ?? null,
            netMinor: $p['net_minor'] ?? null,
            refundedMinor: $p['refunded_amount_minor'] ?? null,
            livemode: $p['livemode'] ?? null,
            sequence: $p['sequence'] ?? null,
            succeededAt: isset($p['succeeded_at']) ? CarbonImmutable::parse($p['succeeded_at']) : null,
            failureReason: $p['reason_code'] ?? $problem['category'] ?? null,
            outcomeUnknown: ($problem['unknown_reason'] ?? null) !== null,
        );
    }

    /** @param array<string, mixed> $data */
    private function billResult(array $data): BillResult
    {
        $bill = $data['bill'] ?? [];
        if (! is_string($bill['id'] ?? null)) {
            throw new GatewayException('TEZCHECK response did not contain a bill id.');
        }

        return new BillResult(
            providerBillId: $bill['id'],
            paymentUrl: $data['payment_url'] ?? null,
            expiresAt: isset($bill['available_until']) ? CarbonImmutable::parse($bill['available_until']) : null,
            providerState: isset($bill['state']) ? 'bill:'.$bill['state'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed> the response's "data" member, or the whole body when $whole
     */
    private function call(PaymentProviderAccount $account, string $method, string $path, array $body = [], ?string $idempotencyKey = null, bool $whole = false): array
    {
        $apiKey = $account->credential('api_key') ?? throw new GatewayException('TEZCHECK api_key is not configured.', 'auth.unauthenticated');
        $json = $method === 'GET' ? '' : json_encode((object) $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $url = rtrim($this->baseUrl, '/').$path;

        $headers = ['Accept' => 'application/json'];
        if ($account->cash_desk_code) {
            $headers['X-Cash-Desk-Code'] = $account->cash_desk_code;
        }
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        if ($account->sign_requests) {
            // Signed afresh on every attempt: each signature is accepted once.
            $timestamp = (string) time();
            $signedPath = parse_url($url, PHP_URL_PATH);
            $headers['X-TezCheck-Timestamp'] = $timestamp;
            $headers['X-TezCheck-Signature'] = 'v1='.hash_hmac('sha256', "{$timestamp}.{$method}.{$signedPath}.".hash('sha256', $json), $apiKey);
        }

        try {
            $pending = Http::withToken($apiKey)->withHeaders($headers)->timeout($this->timeoutSeconds)->connectTimeout(5);
            $response = $method === 'GET'
                ? $pending->get($url)
                : $pending->withBody($json, 'application/json')->send($method, $url);
        } catch (ConnectionException $e) {
            throw new GatewayException('TEZCHECK is unreachable: '.$e->getMessage(), 'network', retryable: true, outcomeUnknown: true);
        }

        if ($response->successful()) {
            $decoded = $response->json();
            if (! is_array($decoded)) {
                throw new GatewayException('TEZCHECK returned a non-JSON success response.', retryable: true, outcomeUnknown: true);
            }

            return $whole ? $decoded : ($decoded['data'] ?? []);
        }

        $error = $response->json('error') ?? [];
        throw new GatewayException(
            (string) ($error['message'] ?? 'TEZCHECK request failed with HTTP '.$response->status()),
            $error['code'] ?? null,
            retryable: (bool) ($error['retryable'] ?? $response->serverError()),
            // A 5xx does not tell us whether the bill was created; the idempotency key makes the retry safe.
            outcomeUnknown: $response->serverError(),
            requestId: $error['request_id'] ?? $response->header('X-Request-Id'),
        );
    }
}
