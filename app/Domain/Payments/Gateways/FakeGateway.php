<?php

namespace App\Domain\Payments\Gateways;

use App\Domain\Payments\Gateways\Data\BillResult;
use App\Domain\Payments\Gateways\Data\CreateBillRequest;
use App\Domain\Payments\Gateways\Data\PaymentSnapshot;
use App\Domain\Payments\Gateways\Data\TransactionPage;
use App\Domain\Payments\Gateways\Data\WebhookEvent;
use App\Domain\Payments\Models\PaymentProviderAccount;
use App\Domain\Payments\PaymentState;
use Carbon\CarbonImmutable;

/**
 * Deterministic in-memory provider for automated tests and local development.
 * It is a second, independent implementation of PaymentGateway, which is also
 * what keeps the domain honest about not depending on TEZCHECK specifics.
 * Registered only outside production.
 */
class FakeGateway implements PaymentGateway
{
    public const CODE = 'fake';

    /** @var array<string, array{request: CreateBillRequest, snapshot: PaymentSnapshot}> keyed by bill id */
    public array $bills = [];

    /** @var array<string, string> idempotency key => bill id */
    private array $idempotency = [];

    /** @var list<GatewayException> thrown, in order, by the next createBill calls */
    public array $createFailures = [];

    public int $createCalls = 0;

    public function code(): string
    {
        return self::CODE;
    }

    public function supportsRefundApi(): bool
    {
        return false;
    }

    public function createBill(PaymentProviderAccount $account, CreateBillRequest $request): BillResult
    {
        $this->createCalls++;
        if ($failure = array_shift($this->createFailures)) {
            throw $failure;
        }

        $id = $this->idempotency[$request->idempotencyKey] ??= 'fake_bill_'.(count($this->bills) + 1);
        $this->bills[$id] ??= [
            'request' => $request,
            'snapshot' => new PaymentSnapshot(PaymentState::Pending, 'active', $id, null, $request->externalReference, $request->amountMinor, livemode: true),
        ];

        return new BillResult($id, "https://pay.fake.test/{$id}", CarbonImmutable::now()->addMinutes(30), 'active');
    }

    public function fetchBill(PaymentProviderAccount $account, string $providerBillId): PaymentSnapshot
    {
        return $this->bills[$providerBillId]['snapshot'] ?? throw new GatewayException('Bill not found.', 'resource.not_found');
    }

    public function cancelBill(PaymentProviderAccount $account, string $providerBillId, string $idempotencyKey, ?string $reason = null): void
    {
        $current = $this->fetchBill($account, $providerBillId);
        if ($current->state !== PaymentState::Pending) {
            throw new GatewayException('Bill cannot be cancelled.', 'resource.state_invalid');
        }
        $this->setState($providerBillId, PaymentState::Canceled);
    }

    public function reissueBill(PaymentProviderAccount $account, string $providerBillId, string $idempotencyKey): BillResult
    {
        $this->fetchBill($account, $providerBillId);

        return new BillResult($providerBillId, "https://pay.fake.test/{$providerBillId}?r=".uniqid(), CarbonImmutable::now()->addMinutes(30), 'active');
    }

    public function listTransactions(PaymentProviderAccount $account, ?string $cursor = null, int $limit = 100): TransactionPage
    {
        return new TransactionPage(array_values(array_map(fn ($b) => $b['snapshot'], $this->bills)), null);
    }

    public function parseWebhook(PaymentProviderAccount $account, string $rawBody, array $headers): WebhookEvent
    {
        $secret = (string) $account->credential('webhook_secret');
        if ($secret === '' || ! hash_equals(hash_hmac('sha256', $rawBody, $secret), $headers['x-fake-signature'] ?? '')) {
            throw new InvalidWebhookException('Signature mismatch.');
        }
        $body = json_decode($rawBody, true);

        return new WebhookEvent($body['id'], null, 'payment.'.$body['state'], $this->bills[$body['bill_id']]['snapshot'], $body);
    }

    /** Test helper: what the provider would report from now on. */
    public function setState(string $billId, PaymentState $state, ?int $feeMinor = null, ?int $refundedMinor = null): PaymentSnapshot
    {
        $old = $this->bills[$billId]['snapshot'];

        return $this->bills[$billId]['snapshot'] = new PaymentSnapshot(
            state: $state,
            providerState: $state->value,
            providerBillId: $billId,
            providerPaymentId: 'fake_pay_'.$billId,
            externalReference: $old->externalReference,
            amountMinor: $old->amountMinor,
            feeMinor: $feeMinor ?? $old->feeMinor,
            netMinor: $feeMinor !== null ? $old->amountMinor - $feeMinor : $old->netMinor,
            refundedMinor: $refundedMinor ?? $old->refundedMinor,
            livemode: true,
            succeededAt: $state->hasCaptured() ? CarbonImmutable::now() : null,
        );
    }
}
