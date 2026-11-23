# ADR-007: Payment provider abstraction

**Status:** Accepted · **Date:** 2026-11-19

## Context

The first provider is TEZCHECK, itself an aggregator over Click, Payme, Uzum and others. Access to its merchant API is subject to commercial onboarding that has not happened yet, and its public documentation leaves gaps (no refund endpoint, no receipts, no published fees). The product must not be coupled to one provider's shapes, and must be testable today without provider access.

## Decision

A `PaymentGateway` interface is the only way domain code reaches a provider. It deals in normalized value objects (`CreateBillRequest`, `BillResult`, `PaymentSnapshot`, `WebhookEvent`). Each provider is one adapter class, registered in a `GatewayRegistry` keyed by a provider code that is stored on accounts and payments.

- The internal state model (`PaymentState`) is ours. Adapters map into it and also hand back the provider's original state string, which is stored verbatim.
- Credentials are per tenant, optionally per branch (`payment_provider_accounts`), encrypted, and opaque to the domain.
- Differences in capability are expressed on the interface (`supportsRefundApi()`), not by `if provider == …` in domain code.
- Webhook authentication is the adapter's job (`parseWebhook`); what to do with a verified event is the domain's.
- A `FakeGateway` implements the same interface for tests and local development.

## Alternatives considered

- **Call TEZCHECK directly from booking/payment services.** Least code now; every future provider would touch booking and finance logic, and tests would need HTTP fakes everywhere.
- **Adopt a multi-gateway package (e.g. Omnipay).** None has a TEZCHECK driver, and their model is card authorize/capture rather than hosted bills with webhooks and reconciliation; we would write the adapter anyway and inherit an ill-fitting interface.
- **One "universal" webhook endpoint that sniffs the provider.** Rejected: the URL names the provider and the account, so we know which secret must verify the body before parsing any of it.

## Consequences

- Adding a provider is an adapter plus one registration line; booking, finance and bot code are untouched.
- The domain can only use what the interface exposes. Provider-specific extras (TEZCHECK balance, stats, payment-method lists) need a deliberate interface addition.
- Lowest-common-denominator risk is accepted for now: with one real provider the interface is necessarily shaped by it (bills, not card tokens). It will need revisiting when a provider with a different flow is added.
- Having a second implementation (`FakeGateway`) from day one keeps TEZCHECK specifics from leaking: anything the fake cannot express is a smell.
