<?php

namespace App\Domain\Payments\Gateways;

use App\Domain\Payments\Gateways\Data\BillResult;
use App\Domain\Payments\Gateways\Data\CreateBillRequest;
use App\Domain\Payments\Gateways\Data\PaymentSnapshot;
use App\Domain\Payments\Gateways\Data\TransactionPage;
use App\Domain\Payments\Gateways\Data\WebhookEvent;
use App\Domain\Payments\Models\PaymentProviderAccount;

/**
 * The only surface booking, finance and bot code may use to reach a payment
 * provider. Adding a provider means adding one implementation of this
 * interface and registering it; nothing else changes.
 *
 * Implementations translate provider states into PaymentState and must keep
 * the provider's original state string in the snapshot.
 */
interface PaymentGateway
{
    public function code(): string;

    /** Whether refunds can be initiated through the provider's API (as opposed to its dashboard). */
    public function supportsRefundApi(): bool;

    /** Must be safe to repeat with the same idempotency key. */
    public function createBill(PaymentProviderAccount $account, CreateBillRequest $request): BillResult;

    public function fetchBill(PaymentProviderAccount $account, string $providerBillId): PaymentSnapshot;

    public function cancelBill(PaymentProviderAccount $account, string $providerBillId, string $idempotencyKey, ?string $reason = null): void;

    /** Issue a fresh checkout URL for an existing bill, invalidating the previous one. */
    public function reissueBill(PaymentProviderAccount $account, string $providerBillId, string $idempotencyKey): BillResult;

    public function listTransactions(PaymentProviderAccount $account, ?string $cursor = null, int $limit = 100): TransactionPage;

    /**
     * Authenticate and decode a webhook delivery.
     *
     * @param  array<string, string>  $headers  lower-cased header names
     *
     * @throws InvalidWebhookException when the signature or timestamp is not acceptable
     */
    public function parseWebhook(PaymentProviderAccount $account, string $rawBody, array $headers): WebhookEvent;
}
