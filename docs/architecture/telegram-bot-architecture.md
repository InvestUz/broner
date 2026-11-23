# Telegram bot architecture

## Shape

One bot infrastructure serves every tenant. A row in `telegram_bots` is one bot the platform operates:

- `organization_id = null` — the **shared platform bot**. A chat enters a tenant through a deep link (`t.me/<bot>?start=org_<slug>`); the choice is stored on the chat.
- `organization_id = N` — a **tenant's own bot**. Every chat on it belongs to that tenant; deep-link tenant payloads are ignored.

Both kinds run through the same webhook endpoint, queue job and handler. Bot tokens and webhook secrets are stored encrypted (`encrypted` cast) and are hidden from serialization.

## Update pipeline

```mermaid
sequenceDiagram
    participant TG as Telegram
    participant WH as TelegramWebhookController
    participant Q as Queue
    participant H as BotUpdateHandler
    participant D as Domain services

    TG->>WH: POST /api/webhooks/telegram/{bot public id}<br/>X-Telegram-Bot-Api-Secret-Token
    WH->>WH: find active bot, constant-time compare secret
    WH->>WH: INSERT (bot, update_id) — ignore if seen
    WH->>Q: ProcessTelegramUpdate(bot id, update)
    WH-->>TG: 200 (always, once authenticated)
    Q->>H: handle(bot, update)
    H->>D: BookingService / PaymentService / ReportService / TelegramLinkService
    H->>TG: sendMessage
```

- **Authentication.** The URL contains the bot's public UUID, which only selects the bot. Proof is the `X-Telegram-Bot-Api-Secret-Token` header, the secret given to `setWebhook`, compared with `hash_equals`. Missing, wrong, or unknown bot → `401`.
- **Idempotency.** Telegram redelivers until it gets a 2xx. `telegram_updates` has a unique `(telegram_bot_id, update_id)`; a redelivery is acknowledged and dropped.
- **Asynchrony.** The endpoint does no domain work. `ProcessTelegramUpdate` runs on the queue (3 tries, 5 s backoff), so a slow provider call never holds Telegram's connection open.
- **Scope.** Only private chats with human users are handled. Groups, channels and other bots are ignored.

## Identity and membership

Telegram tells us a user id. It does not tell us who that person is in any organization, and a username can be changed at will. So:

**Customers** are self-service. Messaging a bot in a tenant context creates (or finds) a `customers` row keyed by `(organization_id, telegram_user_id)`. The same person is a separate customer in each tenant. This grants nothing beyond acting on their own bookings.

**Staff** rights come from exactly one thing: an unrevoked row in `telegram_staff_links` pointing at an active `memberships` row. That row can only be created like this:

1. A staff member, already signed in to the web application, calls `POST /api/v1/organizations/{org}/telegram/link-tokens`.
2. The server issues a random 40-character token, stores only its SHA-256 hash, valid for 10 minutes, bound to that membership.
3. The person opens `t.me/<bot>?start=link_<token>`. The bot redeems it inside a transaction with a row lock: unknown, used, expired, or belonging to a different tenant than a tenant-bound bot → rejected. Otherwise the token is marked used and the link is created.

Consequences:

- A Telegram username, chat id, or deep-link parameter alone never proves membership.
- The token is single-use; a second Telegram account cannot reuse it.
- Re-linking replaces the previous link for that membership.
- **Revocation** is `DELETE /api/v1/organizations/{org}/telegram/link` or `/unlink` in the chat. Staff status is re-read from the database on every update, so revoking a link or deactivating a membership takes effect on the next message.
- Customers can `/unlink` too: it stops Telegram notifications for that tenant until they message the bot again.

## Tenant isolation rules

1. The organization for an update comes from the bot (tenant bot) or from the chat's stored context (shared bot). It never comes from a button payload.
2. Every id in callback data (`svc:12`, `cancel:40`, `pay:40:f`) is re-resolved with `where organization_id = <that organization>`, and bookings additionally with `where customer_id = <this customer>`. An id from another tenant is "not found".
3. A staff link made on tenant A's bot confers nothing on tenant B's bot. A's link token cannot be redeemed on B's bot.
4. On the shared bot, a staff member's reports are computed for the organization of their link, whatever other tenants are doing.

`TelegramSecurityTest` exercises each of these.

## Conversation state

`telegram_chats` holds one row per (bot, user): the current organization, the user's language, and a small JSON draft (selected service, branch, employee, date, or the booking being rescheduled). State is deliberately minimal — every step re-validates against the database, so a stale or forged button cannot push the flow somewhere invalid.

Language: the Telegram client's `language_code` if it is `uz`, `ru` or `en`, otherwise the organization's default.

## Mini App

The Mini App is a web client of the same REST API under `/api/v1/tma/{bot public id}/…`. Each request carries the raw `initData` string:

```
Authorization: tma <initData>
```

`InitDataValidator` verifies it on every request as Telegram specifies: build the data-check-string from all fields except `hash`, sorted by key and joined with `\n`; derive `secret_key = HMAC_SHA256(key "WebAppData", bot token)`; compare `HMAC_SHA256(secret_key, data-check-string)` to `hash` in constant time; reject if `auth_date` is older than `TELEGRAM_INIT_DATA_MAX_AGE` (default one hour). The customer's identity is the verified `user.id`; nothing in the request body can override it. `initDataUnsafe` is never trusted.

## Payments in Telegram

The bot never handles money. Tapping "Pay" calls `PaymentService::initiateForBooking(..., Channel::TelegramBot)` and sends the provider-hosted checkout URL as a URL button. The booking becomes paid only when the provider confirms through the payment webhook or reconciliation; the customer then receives a confirmation through the notification system. Secret keys never reach the Telegram client.

## Capability status

| Role | Capability | Status |
|---|---|---|
| Customer | Registration (automatic on first contact), select branch / service / employee, find slots | Implemented |
| Customer | Create, reschedule, cancel bookings | Implemented |
| Customer | Payment links and payment confirmations | Implemented |
| Customer | Booking list with payment status | Implemented (upcoming bookings) |
| Customer | Reminders | Implemented (`bookings:send-reminders`) |
| Customer | Receipts | Not implemented — depends on what the provider exposes; see payment-provider-contracts.md |
| Customer | Feedback | Implemented — 1–5 rating buttons after a completed visit, optional comment as the next message |
| Employee | Secure account linking, revocation, re-linking | Implemented |
| Employee | Daily appointments (`/today`), marking a visit completed | Implemented |
| Employee | Work schedule (`/schedule`) | Implemented |
| Employee | Check in and check out (`/checkin`, `/checkout`) | Implemented — self-declared; no location or device check |
| Employee | Assigned tasks and status updates (`/tasks`) | Implemented |
| Employee | Photo and text reports | Implemented — the Telegram `file_id` of the photo is stored; the image itself is not downloaded |
| Employee | Operational notifications | Implemented for bookings, new tasks and overdue tasks |
| Employee | Personal KPI summary (`/kpi`) | Implemented — month to date |
| Manager | Booking notifications | Implemented |
| Manager | Approve or reject configured requests | Implemented for bookings, when the organization sets `require_booking_approval`; buttons on the notification |
| Manager | Attendance monitoring (`/attendance`) and late-arrival alerts | Implemented |
| Manager | Assign (`/assign`) and monitor (`/tasks`) tasks, overdue alerts | Implemented — a task assigned in chat is due by the end of the next day; the web API takes an explicit due time |
| Manager | Daily operational summary (`/summary`), branch performance (`/branches`) | Implemented |
| Owner | Daily report, revenue by channel (`/report`), payment summaries (`/branches`) | Implemented |
| Owner | Employee performance (`/team`) | Implemented |
| Owner | Business alerts | Implemented for bookings, payments, late arrivals and overdue tasks |
| Owner | AI analytics query (`/ask`) | Implemented with Claude; switched on by setting `ANTHROPIC_API_KEY`. Not yet run against the live API |

### Staff flows

Staff commands live in `StaffBotFlows` (a trait of `BotUpdateHandler`) and call `AttendanceService`, `TaskService`, `KpiService`, `BookingService` and `ReportService` — the same services behind `/api/v1/organizations/{org}/…` for the web. Each one resolves the caller's membership from their link, loads records inside that membership's organization, and lets the service decide whether the action is allowed. A manager bound to a branch sees and acts on that branch only.

Three steps wait for the person's next message instead of a button: a task report (text, or a photo with a caption), the title of a task being assigned, and a feedback comment. The pending step is stored on the chat and is dropped as soon as any command is sent.

### AI analytics

`/ask <question>` is owner-only. The handler gathers the owner's own organization's reports for the last 30 days (channels, branch payments, team KPI) and passes the question and that data to an `AnalyticsAssistant`. The assistant receives nothing else and has no way to query the database, so what it can talk about is bounded by what the owner may already see.

`ClaudeAnalyticsAssistant` implements it with the official Anthropic PHP SDK (`anthropic-ai/sdk`), model `claude-opus-5-5` unless `ANTHROPIC_MODEL` says otherwise. It makes one Messages request per question, with no tools, and replies in the chat's language. It is bound only when `ANTHROPIC_API_KEY` is set; otherwise `/ask` answers that the feature is not set up.

Two things to know before switching it on:

- **Data leaves the application.** Each question sends that organization's 30-day figures to Anthropic's API, including the organization name and employee names (they are part of the team report). No customer names, phone numbers or payment references are included.
- **It has not been run against the live API.** The tests drive the real SDK over a canned HTTP transport, which checks the request we build and how we read the response, not the quality of the answers.

There is no per-owner rate limit on `/ask` yet, so each question is a billed request.

## Operations

- Register a bot from the Super Admin panel (`/platform`): add it, then press "Connect to Telegram". Doing the same by hand: create the `telegram_bots` row, then call Telegram `setWebhook` with `url = https://<host>/api/webhooks/telegram/<public_id>`, `secret_token = <webhook_secret>`, `allowed_updates = ["message","callback_query"]`.
- A queue worker must be running (`php artisan queue:work`).
- Rotate a webhook secret by updating the row and calling `setWebhook` again.
