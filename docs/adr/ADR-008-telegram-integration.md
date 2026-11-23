# ADR-008: Telegram integration

**Status:** Accepted · **Date:** 2026-11-19

## Context

The Telegram bot is part of the first commercial release, for customers and for staff. One infrastructure must serve many organizations without one tenant's users or staff reaching another's data. Telegram provides a user id and a delivery mechanism; it provides no proof of who a user is inside a business.

## Decision

**Transport.** Webhooks, not long polling. The endpoint authenticates (`X-Telegram-Bot-Api-Secret-Token`), de-duplicates on `update_id`, enqueues a job and returns. All domain work happens on the queue.

**Client library.** The Bot API is called directly over HTTP behind a two-method `TelegramClient` interface (`sendMessage`, `answerCallback`). No bot framework.

**Bots and tenants.** A `telegram_bots` table. A bot is either dedicated to one organization or shared (tenant chosen by deep link and remembered per chat). Both go through the same code.

**Identity.** Customers are created per (organization, Telegram user id) on first contact. Staff rights exist only through a link created by redeeming a one-time, hashed, 10-minute token issued to an authenticated web session. Links are revocable and re-checked on every update.

**Mini App.** A client of the same REST API. Raw `initData` is sent on each request and verified server-side with the bot token per Telegram's algorithm; no session is issued.

**Logic.** `BotUpdateHandler` holds conversation flow and wording only and calls the shared domain services.

## Alternatives considered

- **A bot framework (Telegraph, Nutgram, BotMan).** They bring conversation abstractions and multi-bot helpers, but also their own state storage and routing that would sit beside ours, and a dependency whose release cadence we do not control on a security-relevant path. The surface we need from the Bot API is two methods. Revisit if the conversation tree grows large.
- **One bot per tenant only.** Clean isolation, but every small business would need to create a bot with BotFather before taking a booking. Supported, not required.
- **Shared bot only.** Simplest to operate, but larger tenants want their own name and avatar.
- **Linking staff by phone number shared in chat.** Depends on the phone on file being correct and on Telegram contact sharing; a one-time token from an authenticated session is a stronger and simpler proof.
- **Issuing an API token after initData verification.** Fewer HMACs per request, but adds token storage and expiry for no real gain at this scale.

## Consequences

- Customers on the shared bot must arrive through a link or QR code from the business; the bot does not offer a public directory of tenants (which would also leak the tenant list).
- A queue worker is a hard dependency for the bot to answer at all.
- Writing against the raw Bot API means we own retries, rate limiting (Telegram allows roughly 30 messages per second per bot) and any richer features (media, payments API) when they are needed. Outbound rate limiting is not implemented yet.
- Conversation state is a small JSON blob per chat; a long multi-step flow (e.g. task reports with photos) will need a more explicit state machine.
