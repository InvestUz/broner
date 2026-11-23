# Payment architecture

## Principles

1. **The provider decides whether money moved.** An online payment becomes `succeeded` only from a provider snapshot that arrived through a signature-verified webhook or through reconciliation. Browser redirects, client requests and bot taps can start a payment and read one; they cannot settle one.
2. **Provider-independent domain.** Booking, finance and bot code talk to `PaymentService`. Providers sit behind `PaymentGateway`. TEZCHECK is one adapter.
3. **Integer money.** Every amount is an integer in minor units (tiyin for UZS; 1 UZS = 100 tiyin). There is no floating-point arithmetic anywhere in the money path; percentages are basis points with `intdiv`.
4. **Append-only audit.** State transitions and ledger entries are never updated or deleted — enforced by the model and by database triggers.

## Model

| Table | Purpose |
|---|---|
| `payment_provider_accounts` | A tenant's credentials with one provider. `branch_id` set = branch-level cash desk; null = organization-wide. Credentials are an encrypted JSON blob. |
| `payments` | One row per bill / offline payment. Internal `state`, verbatim `provider_state`, provider references, amounts, channel, branch. |
| `payment_state_transitions` | Append-only: every state change with source (`api`, `webhook`, `reconciliation`, `staff`, `system`), reference and actor. |
| `payment_webhook_events` | Every authenticated webhook body, unique on `(provider, event_id)`, with what was done with it. |
| `ledger_entries` | Append-only double-entry ledger. |
| `refunds` | Refund requests and their outcome. |
| `commissions` | Employee commission accrued per captured payment. |
| `reconciliation_runs` | Result of each account reconciliation, including unmatched provider transactions. |

Branch-level cash desks: `PaymentProviderAccount::resolveFor(org, branch)` prefers the branch's own account and falls back to the organization-wide one, so each branch can settle into its own desk and be reported separately.

## States

```mermaid
stateDiagram-v2
    [*] --> pending
    pending --> processing
    pending --> succeeded
    pending --> failed
    pending --> canceled
    pending --> expired
    processing --> succeeded
    processing --> failed
    processing --> canceled
    processing --> expired
    failed --> processing
    failed --> succeeded: late success (flagged)
    canceled --> succeeded: late success (flagged)
    expired --> succeeded: late success (flagged)
    succeeded --> partially_refunded
    succeeded --> refunded
    succeeded --> disputed
    succeeded --> charged_back
    partially_refunded --> refunded
    partially_refunded --> disputed
    partially_refunded --> charged_back
    disputed --> succeeded
    disputed --> partially_refunded
    disputed --> refunded
    disputed --> charged_back
    refunded --> [*]
    charged_back --> [*]
```

`PaymentState::canTransitionTo()` is the whole rule. Two properties matter most:

- Captured money never returns to an unpaid state. Once `succeeded`, an incoming `processing`, `failed` or `expired` is ignored as stale.
- A success after `failed`, `canceled` or `expired` **is** accepted — the customer was charged, so the books must show it — and the payment is flagged `requires_review`. TEZCHECK's documentation notes a bill can be expired and paid at once, which is exactly this case.

Each provider's own state string is stored untouched in `provider_state` (for TEZCHECK bills without a payment attempt, prefixed `bill:`), so nothing is lost in normalization.

## Lifecycle

```mermaid
sequenceDiagram
    participant C as Customer (web / bot / Mini App)
    participant PS as PaymentService
    participant G as Gateway (TEZCHECK)
    participant WH as Webhook endpoint
    participant B as Booking, ledger, notifications

    C->>PS: initiateForBooking(booking, purpose, channel)
    PS->>PS: INSERT payment (pending, idempotency key) — committed
    PS->>G: createBill(amount, external_reference, Idempotency-Key)
    G-->>PS: bill id, checkout URL (returned once)
    PS-->>C: checkout URL
    C->>G: pays on the provider's page
    G->>WH: payment.succeeded (signed)
    WH->>WH: verify signature + timestamp, de-duplicate
    WH->>PS: applyProviderSnapshot
    PS->>B: one transaction: payment, transition, ledger,<br/>booking totals, commission
    PS-->>B: after commit: PaymentSucceeded → notifications
    C->>PS: GET payment status (read-only poll after redirect)
```

The payment row is committed **before** the provider is called. If the call times out we still know a bill may exist and which idempotency key to retry with.

### One settlement transaction

`PaymentService::applyLocked()` runs under `SELECT … FOR UPDATE` on the payment and, in a single database transaction: updates the payment, appends the transition, posts ledger entries, recomputes the booking's `paid_minor` / `refunded_minor` / `payment_status` (confirming the booking if its deposit is now covered), and accrues commission. Domain events are dispatched after commit. Either all of it happens or none of it does; a booking cannot say "paid" while the payment says otherwise.

Booking totals are always **recomputed from the payments table** inside that transaction, never incremented, so replays cannot double-count.

## Security requirements → implementation

| # | Requirement | Where |
|---|---|---|
| 1 | No state change from browser redirects | `return_url` is only forwarded to the provider. `GET /public/payments/{ref}` is read-only. No public route writes payment state. |
| 2 | Verify webhook signatures | `TezcheckGateway::parseWebhook` — HMAC-SHA256 over `{timestamp}.{delivery_id}.{raw body}`, constant-time, any of the account's secrets (rotation). |
| 3 | Validate timestamps, prevent replay | Deliveries older or newer than 300 s are rejected; event ids are unique. |
| 4 | Idempotent webhook processing | Unique `(provider, event_id)` inserted in the same transaction as the effect. |
| 5 | Duplicate and out-of-order deliveries | Duplicates → `duplicate`. Lower or equal provider `sequence` → `stale`. Illegal transition → `stale`. |
| 6 | Reconciliation | `ReconciliationService` — per payment and per account; hourly schedule. |
| 7 | Store provider references | `provider_bill_id`, `provider_payment_id`, `provider_state`, raw webhook payloads. |
| 8 | Never store card numbers or CVV | Checkout is provider-hosted. No card field exists in the schema or the API. |
| 9 | Encrypt API credentials | `encrypted:array` cast on `credentials`; checkout URLs and bot tokens are encrypted too. Uses `APP_KEY`. |
| 10 | No secrets to frontend or Telegram | Credentials and idempotency keys are `$hidden`; clients get `Payment::toPublicArray()` only. |
| 11 | Immutable financial audit trail | `ledger_entries`, `payment_state_transitions`: model guard plus `BEFORE UPDATE/DELETE` triggers (PostgreSQL and SQLite). |
| 12 | Safe retries and recovery | Stable idempotency key and byte-identical body per bill; `payments:recover-bills`; unknown outcomes never fail or settle a payment. |

Two further guards came out of reading the provider documentation:

- **Environment.** TEZCHECK has no separate sandbox; test payments arrive on the same endpoint marked `environment: "test"`. A snapshot with `livemode = false` is refused for an account whose `mode` is `live`.
- **Amount.** A snapshot whose amount differs from the bill is refused and the payment is flagged for review.

Cross-tenant: a webhook is matched to a payment only within the organization that owns the account whose secret verified it. A valid signature from one tenant cannot move another tenant's payment.

## Failure handling

| Situation | Behaviour |
|---|---|
| Provider unreachable / 5xx while creating a bill | Payment stays `pending` with no URL. The caller gets a normal response ("link is being prepared"). `payments:recover-bills` (every minute) retries with the same idempotency key. |
| Still no bill after 23 h | Payment is failed and flagged for review — past the provider's 24 h idempotency window a retry could create a second bill. |
| Provider rejects the bill (4xx) | Payment `failed` with the provider's error code. |
| Customer abandons checkout | Asking to pay again returns the same open payment and URL. When the bill lapses, `payments:expire-stale` asks the provider first and only then marks it `expired`. |
| Provider reports "outcome unknown" | No state change. Resolved by a later webhook or reconciliation. |
| Payment fails | Booking stays unpaid, customer is notified, a new payment can be started. |
| Webhook lost | Hourly reconciliation, or on demand: `POST …/payments/{ref}/reconcile`. |
| Webhook handler crashes | The event row rolls back with the effect, we return 5xx, and the provider's retry is processed normally. |

## Business rules

- **Full / deposit / partial.** `full` charges what is still owed; `deposit` charges the uncovered part of the service's deposit; `partial` charges a given amount up to what is owed. Each is its own bill.
- **Discounts** are applied to the booking total at creation (`discount_minor`), so payments simply work against the discounted total.
- **Cash and offline** payments (`cash`, `card_terminal`, `bank_transfer`) are recorded by staff through `recordOffline`, authorized against the actor's membership and branch, and settle immediately. They go through the same settlement transaction and ledger.
- **Multiple payment methods** per booking are supported: any mix of online bills and offline payments.
- **Refunds.** Offline: immediate. Online: only as far as the provider supports it — see below.
- **Commissions.** On first capture, `commission_bps` of the employee's membership × the captured amount. Reversal on refund is not implemented.
- **Cancelling a booking never moves money.** A paid deposit stays recorded until someone explicitly refunds it.

## Fees and proceeds

Four figures are kept apart per payment:

| Figure | Source |
|---|---|
| Gross | `amount_minor` |
| Provider fee | `provider_fee_minor` — whatever the provider reports. `null` means *not reported yet*, which reports count as `fee_unknown` instead of treating as zero. |
| Platform fee | `platform_fee_minor` = gross × `organizations.platform_fee_bps` ÷ 10 000, fixed at capture. Online payments only: cash, terminal and bank-transfer payments recorded at the desk carry no platform fee. Defaults to 0 until a commercial rate exists. |
| Net merchant proceeds | gross − provider fee − platform fee − refunds |

No provider fee rate or settlement schedule is assumed anywhere. TEZCHECK publishes neither; fees are taken per payment from `fee_minor`.

## What TEZCHECK's documented API does not offer

Verified against the public documentation on 2026-11-19. These shape the design and should be confirmed with TEZCHECK:

- **No refund endpoint.** Refund *states* exist, but no call to create one. An online refund request is stored as `manual_required`; staff issue it in the TEZCHECK dashboard; amounts move when TEZCHECK reports `partially_refunded` / `refunded`.
- **No receipt endpoint.** Customers get a receipt link on TEZCHECK's page; it is not exposed to the API.
- **No per-bill expiry.** `available_until` comes from platform settings.
- **A bill is paid once, in full.** Partial payment of a bill is not documented; partial payments here are separate bills.
- **Webhook endpoints are registered in the dashboard**, one signing secret each, shown once.
- **UZS only**, minimum 1 000 UZS by default.

Details and the full mapping are in [docs/api/payment-provider-contracts.md](../api/payment-provider-contracts.md).

## Scheduled work

| Command | Schedule | Purpose |
|---|---|---|
| `payments:recover-bills` | every minute | Retry bill creation after outages |
| `payments:expire-stale` | every 5 minutes | Close abandoned checkouts after checking with the provider |
| `payments:reconcile` | hourly | Compare each provider account with local records |
