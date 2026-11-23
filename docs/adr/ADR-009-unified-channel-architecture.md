# ADR-009: Unified channel architecture

**Status:** Accepted · **Date:** 2026-11-19

## Context

Web and Telegram launch together and must behave identically: the same availability, prices, deposits, payment rules and permissions. More channels are expected (mobile app, external API, physical POS). Owners want to compare channels.

## Decision

1. **One domain layer, thin adapters.** Business rules live in services under `app/Domain` (`BookingService`, `PaymentService`, …). The REST controllers and the bot handler translate input into calls on those services and render the result. They contain no rules of their own.
2. **API-first.** The web frontend and the Mini App are clients of the versioned REST API (`/api/v1`). The bot is a server-side adapter calling the same services in-process.
3. **Channel is a first-class, typed value.** A `Channel` enum is recorded on every booking and every payment, set by the adapter from how the request was authenticated — never taken from client input. Future channels are already enum cases.
4. **One error vocabulary.** Rule violations are `DomainException` with a stable code, rendered per channel.
5. **Modular monolith.** One Laravel application, one database, modules separated by namespace (`Tenancy`, `Booking`, `Payments`, `Telegram`, `Notifications`, `Reporting`, `Shared`).

## Alternatives considered

- **Bot as an external client of the public REST API.** Purest "API-first", but the bot would need its own service credentials and an HTTP hop for every tap, and would be limited to what the public API exposes. Calling services in-process gives the same single source of rules with less machinery. The Mini App, which really is a remote client, does use the API.
- **Separate bot service with its own database.** Independent deployment, at the price of duplicated rules or a synchronous dependency on the core for every step — exactly the duplication the requirement forbids.
- **Channel inferred later from user agent or route logs.** Not reliable enough to report revenue on.

## Consequences

- A rule changes once and applies everywhere; cross-channel tests can assert it.
- Adapters must stay disciplined. The review rule: if a controller or the bot handler needs an `if` about business state, it belongs in a service.
- Booking and payment channels can differ (book on web, pay in Telegram). Both are kept, and reports state which one each figure uses.
- A monolith means the bot, API and payment webhooks scale together. Queue workers can be scaled separately, which covers the bursty parts (updates, notifications).
- Multi-tenancy is enforced by explicit `organization_id` scoping in services and adapters, not by a global query scope. This is deliberate for now — nothing is hidden — but it relies on every query being written correctly. If ADR-001…006 of the original architecture prescribe a different tenancy mechanism, this needs reconciling with them.
