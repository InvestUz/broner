# Payment provider contracts

Two contracts are described here: the internal one every provider adapter implements, and the external one for TEZCHECK as its public documentation describes it.

## 1. Internal contract: `PaymentGateway`

`App\Domain\Payments\Gateways\PaymentGateway`. Domain code uses nothing else to reach a provider.

| Method | Purpose | Must guarantee |
|---|---|---|
| `code(): string` | Provider identifier stored on payments and accounts | Stable |
| `supportsRefundApi(): bool` | Can refunds be initiated by API? | — |
| `createBill(account, CreateBillRequest): BillResult` | Create a single-use bill for a fixed amount | Repeating the call with the same `idempotencyKey` returns the same bill |
| `fetchBill(account, billId): PaymentSnapshot` | Current truth about a bill | Read-only |
| `cancelBill(account, billId, idempotencyKey, reason)` | Make a bill unpayable | Throws `GatewayException` with `providerCode = resource.state_invalid` if it is paid or being paid |
| `reissueBill(account, billId, idempotencyKey): BillResult` | New checkout URL for the same bill | Old URL stops working |
| `listTransactions(account, cursor, limit): TransactionPage` | Page through the provider's payment feed | Newest first; `nextCursor = null` at the end |
| `parseWebhook(account, rawBody, headers): WebhookEvent` | Authenticate and decode a delivery | Throws `InvalidWebhookException` unless signature and timestamp are valid |

### `CreateBillRequest`

`amountMinor` (int), `currency`, `title`, `externalReference` (our `payments.reference`, a UUID), `idempotencyKey`, optional `description`, `returnUrl`.

### `PaymentSnapshot`

What a provider says about one payment, normalized. **Null means "not stated", never zero.**

| Field | Notes |
|---|---|
| `state` | Internal `PaymentState`, or null if the provider's state has no meaning for us |
| `providerState` | The provider's own string, verbatim |
| `providerBillId`, `providerPaymentId`, `externalReference` | References |
| `amountMinor`, `feeMinor`, `netMinor`, `refundedMinor` | Integer minor units |
| `livemode` | False for test-environment payments |
| `sequence` | Provider's ordering number for this payment's events, if any |
| `succeededAt`, `failureReason` | |
| `outcomeUnknown` | The provider itself does not know the result yet. Neither fail nor settle. |

### Errors

`GatewayException` carries `providerCode`, `retryable` (safe to repeat with the same key), `outcomeUnknown` (the request may or may not have taken effect) and `requestId`.

### Adding a provider

1. Implement `PaymentGateway`.
2. Register it in `AppServiceProvider` (`$registry->register(...)`).
3. Create `payment_provider_accounts` rows with `provider = <code>`.
4. Point the provider's webhooks at `POST /api/webhooks/payments/<code>/<account public_id>`.

`FakeGateway` is a second complete implementation used by tests and local development; it is not registered in production.

---

## 2. TEZCHECK merchant API v1

Source: <https://tezcheck.uz/api-docs>, <https://tezcheck.uz/help>, <https://tezcheck.uz/> as read on **2026-11-19**. The adapter is `App\Domain\Payments\Gateways\Tezcheck\TezcheckGateway`.

> **Verification status.** The adapter is written from the public documentation and tested against faked HTTP. It has not been run against a real TEZCHECK merchant account: there is no access yet. Before go-live, run it with a merchant key against the "Test provider" and settle the open questions at the end of this section.

### Basics

| | |
|---|---|
| Base URL | `https://api.tezcheck.uz/api/merchant/v1` (`TEZCHECK_BASE_URL`) |
| Auth | `Authorization: Bearer <api key>` |
| Cash desk | `X-Cash-Desk-Code: <code>` — selects the desk; grants nothing on its own |
| Format | JSON; ISO 8601 timestamps |
| Currency | UZS only |
| Amounts | Integer tiyin (`amount_minor`); 150 000 UZS = `15000000`. Default minimum `100000` (1 000 UZS) |
| Rate limit | 300 requests / minute → `429 request.rate_limited` |
| Test mode | No separate sandbox. Payments via the "Test provider" carry `environment: "test"`, `livemode: false` |

### Operations

Note the HTTP methods: only `/me` and `/health` are `GET`. **Fetching a bill is `POST /bills/{bill}`**, not `GET`.

| Operation | Used by | Notes |
|---|---|---|
| `GET /health` | — | No key needed |
| `GET /me` | Not yet (onboarding check) | Returns organization, cash desk, and `signed_requests_required` / `request_signed` |
| `POST /cash-desks` | Not yet (onboarding) | Lists desks: `code`, `name`, `mode`, `state`, `accepts_payments` |
| `POST /bills` | `createBill` | Body: `amount_minor`\*, `title`\* (2–191), `description`, `external_reference` (≤128), `return_url` (≤255), `allowed_provider_codes`. Returns `data.bill` and `data.payment_url` |
| `POST /bills/{bill}` | `fetchBill` | Returns `data.bill` (incl. `paid`, `state`, `livemode`) and `data.payment` (or null) |
| `POST /bills/{bill}/cancel` | `cancelBill` | Body: `reason`. Permanent. Paid or in-progress bills → `resource.state_invalid` |
| `POST /bills/{bill}/reissue` | `reissueBill` | New `payment_url`; the previous one is invalidated at once |
| `POST /transactions` | `listTransactions` | Body: `limit` (≤200), `cursor`, `state`. Returns items and `meta.next_cursor` |
| `POST /payment-methods` | Not yet | Methods available on the desk with min/max amounts |
| `POST /balance`, `POST /stats` | Not used | Our reports come from our own ledger |

**`payment_url` is returned once**, on creation (and on reissue). It cannot be fetched later, so it is stored immediately, encrypted.

Identifier prefixes: bill `link_…`, payment `pay_…`, event `oev_…`, webhook delivery `whd_…`.

### Idempotency

`Idempotency-Key` (1–128 printable ASCII) on `POST /bills`, `/cancel`, `/reissue`. Remembered 24 h per API key and desk. Same key + different body → `request.idempotency_key_reused`. Only successful responses are stored.

We send `payments.idempotency_key` for bill creation and `cancel-<payment reference>` for cancellation. Because a retry must be byte-identical, the `return_url` is persisted on the payment.

### Request signing (optional, or required per key)

```
X-TezCheck-Timestamp: <unix seconds>
X-TezCheck-Signature: v1=<hex hmac_sha256(api_key, "{timestamp}.{METHOD}.{path+query}.{sha256_hex(body)}")>
```

±300 s window; each signature is accepted once, so every attempt is re-signed. Enabled per account with `sign_requests`.

### State mapping

Payment states:

| TEZCHECK | Internal |
|---|---|
| `draft`, `open` | `pending` |
| `requires_action`, `processing` | `processing` |
| `succeeded` | `succeeded` |
| `failed` | `failed` |
| `canceled` | `canceled` |
| `expired` | `expired` |
| `partially_refunded` | `partially_refunded` |
| `refunded` | `refunded` |
| `disputed` | `disputed` |
| `charged_back` | `charged_back` |

Bill with no payment attempt yet (`data.payment` null):

| Bill | Internal |
|---|---|
| `paid: true` | `succeeded` |
| `draft`, `active`, `paused` | `pending` |
| `expired` | `expired` |
| `revoked` | `canceled` |
| `exhausted` | no change |

The documentation says to branch on `paid`, not on the bill's `state`, because a bill can be expired and paid at once. The adapter prefers the payment object when present and checks `paid` first otherwise.

`problem.unknown_reason` set → `outcomeUnknown`: no state change.

### Webhooks

Endpoint to register in the TEZCHECK dashboard, one per provider account:

```
POST https://<host>/api/webhooks/payments/tezcheck/<payment_provider_accounts.public_id>
```

| Header | Use |
|---|---|
| `X-Checkout-Timestamp` | Signed; must be within 300 s |
| `X-Checkout-Delivery` | Signed; stable across retries of one delivery |
| `X-Checkout-Signature` | `v1=<hex>`; several comma-separated values during secret rotation — any match is accepted |
| `X-Checkout-Event`, `X-Checkout-Event-Id` | Informational |

Signed string: `{timestamp}.{delivery_id}.{raw body}`, HMAC-SHA256 with the endpoint's signing secret, compared in constant time over the raw bytes.

Body: `id`, `type` (`payment.<state>`), `schema_version`, `created_at`, `mode`, `organization_id`, `cash_desk_id`, `data` { `payment_id`, `state`, `previous_state`, `amount_minor`, `currency`, `external_reference`, `bill_id`, `payment_channel`, `fee_minor`, `net_minor`, `succeeded_at`, `provider_code`, `environment`, `reason_code`, `problem`, `sequence` }.

- **De-duplicate on the body `id`**, not the header: replays get new event headers.
- Use `data.environment`, not top-level `mode`, to tell test from live.
- TEZCHECK retries on 5xx, 429, timeouts and network errors (1 attempt by default, 3 when retries are enabled; 10 s total timeout). It does **not** retry on other 4xx.

Our responses:

| Case | Status | Body `result` |
|---|---|---|
| Applied | 200 | `applied` |
| Already seen | 200 | `duplicate` |
| Older than what we have / illegal transition | 200 | `stale` |
| No change | 200 | `noop` |
| No matching payment in this organization | 200 | `unmatched` |
| Test payment on a live account | 200 | `rejected_environment` |
| Amount differs from the bill | 200 | `rejected_amount` |
| Bad signature, timestamp or missing headers | 401 | — |
| Unknown / inactive account or provider | 404 | — |

### Error format

```json
{ "error": { "code": "…", "message": "…", "status": 422, "request_id": "…", "details": {}, "retryable": false } }
```

Codes the adapter distinguishes: `resource.state_invalid` (cancel refused → reconcile), anything with `retryable: true` or any 5xx (keep the payment pending and retry), everything else on bill creation (payment failed with that code).

### Account credentials

`payment_provider_accounts.credentials` (encrypted JSON):

```json
{ "api_key": "…", "webhook_secrets": ["current", "previous-during-rotation"] }
```

plus columns `cash_desk_code`, `mode` (`live` | `test`), `sign_requests`.

### Not offered by the documented API

- No refund creation endpoint.
- No receipt retrieval.
- No webhook registration by API.
- No expiry or metadata field on bill creation.
- No partial payment of a bill.
- No published fees, limits per method, or settlement schedule.

### Open questions for TEZCHECK

1. How are refunds initiated by a merchant — dashboard only, or an undocumented endpoint?
2. Is the signed `path` in request signing the full path (`/api/merchant/v1/bills`, what the adapter sends) or relative to the version prefix? `GET /me` reports `request_signed` and will tell us on the first real call.
3. Is `X-Checkout-Timestamp` Unix seconds? (Assumed.)
4. Is the receipt link available to the merchant in any payload?
5. What sets `available_until`, and can it be configured per desk?
6. Fee schedule and settlement timing, for display and for checking `fee_minor` against.
7. Does a `payment.failed` attempt leave the bill payable for another attempt? (The adapter allows `failed → processing → succeeded` in case it does.)
