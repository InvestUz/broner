# ADR-010: Financial ledger and reconciliation

**Status:** Accepted · **Date:** 2026-11-19

## Context

Payments arrive through an external provider whose notifications can be duplicated, delayed, reordered or lost, and whose fee for a payment may only become known after the payment succeeds. The business needs gross, provider fees, platform fees and net proceeds kept apart per branch, and an audit trail that cannot be quietly rewritten. Balances must never be computed with floating point.

## Decision

**Money.** Integer minor units everywhere (`*_minor` columns, `unsignedBigInteger`). Rates are basis points; arithmetic is integer (`intdiv`).

**Single writer.** Every payment state change goes through `PaymentService::applyLocked`, under a row lock, in one transaction that also writes the audit record, the ledger entries, the booking totals and the commission. Events fire after commit.

**Append-only audit.** Two tables are never updated or deleted, enforced by a model guard and by database triggers:

- `payment_state_transitions` — from, to, provider state, source, reference, actor, time.
- `ledger_entries` — double-entry postings grouped by `transaction_id`.

**Ledger by convergence.** For a captured payment the ledger should cumulatively show:

| Account | Side | Amount |
|---|---|---|
| `provider_clearing` (online) or `cash_drawer` (offline) | debit | gross − provider fee − returned |
| `provider_fees` | debit | provider fee |
| `platform_fees` | credit | platform fee |
| `merchant_revenue` | credit | gross − platform fee − returned |

"Returned" is the refunded amount, or the whole amount after a chargeback. `LedgerService::sync` computes these targets from the payment row, subtracts what is already posted, and appends only the difference as a new balanced transaction (`payment_captured`, `refund`, `chargeback` or `fee_adjustment`). Calling it again posts nothing. A fee learned later becomes an adjustment entry; history is not edited.

**Ordering and duplicates.** Webhook events are unique on the provider's event id. A snapshot with a provider sequence not greater than the last applied one is stale. A transition the state machine does not allow is stale. Unknown outcomes change nothing.

**Reconciliation.** The provider is the source of truth for online payments. `ReconciliationService` pulls the provider's view — one bill, or the account's transaction feed plus every locally open payment — and applies it through the same `applyProviderSnapshot` entry point as webhooks. Provider transactions with no local payment are stored on the `reconciliation_runs` row for a person to review. Scheduled hourly; also on demand per payment.

**Unknown fees stay unknown.** `provider_fee_minor` is nullable. Reports count such payments as `fee_unknown` rather than showing a net figure that silently assumes zero.

## Alternatives considered

- **No ledger; report from the `payments` table.** Simpler, and the current reports do read `payments` for speed. But a mutable row cannot show *when* a fee or refund was recognized, and offers no independent check. The ledger is that check.
- **Event-sourced payments.** Stronger guarantees and full replay, at a cost in complexity that is not justified for the first release. The transition log plus ledger gives most of the audit value.
- **Post explicit entries per event type** (capture, refund, fee) instead of converging on a target. More conventional, but each handler must then be individually idempotent; with convergence, idempotency is a property of one function.
- **Trust webhooks alone.** TEZCHECK retries at most three times and does not retry on most 4xx; a lost event would leave a paid booking unpaid forever.

## Consequences

- Replays, retries and repeated reconciliation are safe by construction.
- The ledger is per payment. It does not yet model settlement (provider payouts to the merchant's bank), withdrawals, or the platform's own receivables; `provider_clearing` therefore accumulates until a settlement feature posts against it. TEZCHECK's `POST /balance` could support that later.
- Commission accrual is recorded at capture and is not reversed on refund yet.
- Late successes (after failed, canceled or expired) and amount mismatches are flagged `requires_review`; there is no review screen yet, so they must be queried.
- Triggers make the two audit tables awkward to change in migrations; a correction is always a new, compensating row.
- Reports read `payments`; the ledger is the cross-check. A scheduled job comparing the two is a sensible next step and does not exist yet.
