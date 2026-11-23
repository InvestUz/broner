# Notification architecture

One domain, `app/Domain/Notifications`, is the only way anything in the system tells a person something. Booking, payment and bot code raise domain events; they do not know who is notified or how.

## Flow

```mermaid
flowchart LR
    E[Domain event<br/>dispatched after commit] --> N[DomainEventNotifier<br/>who should know?]
    N --> D[NotificationDispatcher.notify]
    D -->|per enabled, reachable channel| R[(notification_deliveries<br/>unique idempotency key)]
    R --> J[SendNotificationDelivery<br/>queued, 5 tries, backoff]
    J --> S[ChannelSender]
    S --> TG[Telegram]
    S --> EM[E-mail]
    S --> SMS[SMS]
    S --> WEBN[Web inbox]
```

1. **Event.** Domain events implement `ShouldDispatchAfterCommit`, so nobody is notified about something that was rolled back.
2. **Audience.** `DomainEventNotifier` maps an event to recipients — the customer; for booking created/cancelled also owners and the managers of that branch.
3. **Dispatch.** For each channel, `NotificationDispatcher` checks the tenant's setting and whether the recipient is reachable there, renders the template, and inserts a delivery row.
4. **Send.** A queued job performs the send and records the outcome.

## Events

| Event | Raised by | Status |
|---|---|---|
| `booking_created` | `BookingService::create` | Live |
| `booking_confirmed` | Booking confirmed directly or by deposit payment | Live |
| `booking_cancelled` | `BookingService::cancel` | Live |
| `booking_reminder` | `bookings:send-reminders` (confirmed bookings within 24 h) | Live |
| `payment_succeeded` | First capture of a payment | Live |
| `payment_failed` | Payment moved to `failed` | Live |
| `daily_report_generated` | `reports:daily` (to owners) | Live |
| `employee_late_arrival` | `attendance:flag-late` — a started shift with no check-in after the grace period (to owners and that branch's managers) | Live |
| `task_assigned` | `TaskService::assign` (to the assignee) | Live |
| `task_overdue` | `tasks:flag-overdue` (to the assignee, owners and that branch's managers) | Live |
| `booking_approval_requested` | A booking created while the organization requires approval (to owners and that branch's managers, with approve / reject buttons in Telegram) | Live |
| `booking_completed` | `BookingService::complete` (to the customer, with 1–5 rating buttons in Telegram) | Live |

Every alert is sent once per subject: the shift, task or booking id is part of the idempotency key.

## Channels

| Channel | Customer reachable when | Staff reachable when | Default |
|---|---|---|---|
| `telegram` | Has a Telegram id, a bot, and has not unlinked | Has an active staff link in this organization | On |
| `email` | Has an e-mail address | Has an e-mail address | On |
| `sms` | Has a phone number | — | **Off** (costs money; opt-in per tenant) |
| `web` | — (no customer inbox yet) | Always | On |

The web channel *is* the delivery row: the dashboard lists a user's `web` deliveries and sets `read_at`.

SMS has a provider boundary (`SmsSender`) but no provider. `LogSmsSender` is bound until one is chosen; it logs that a message was not sent and sends nothing.

## Tenant settings

`notification_settings (organization_id, event, channel, enabled)` — a row overrides the channel default for that event. No row means the default applies.

## Templates and language

Built-in templates live in `lang/{uz,ru,en}/notifications.php`, one subject and body per event, with `:placeholder` substitution. A tenant overrides any of them with a row in `notification_templates (organization_id, event, channel, locale)`.

Resolution order: tenant template for the recipient's locale → tenant template in English → built-in for the locale → built-in English.

Recipient locale: the customer's stored locale if it is one of `uz`, `ru`, `en`; otherwise the organization's `default_locale`.

The delivery row stores the rendered subject and body, so what was sent stays on record even if the template changes later.

## Idempotency

Each delivery has

```
idempotency_key = sha256(organization | event | channel | recipient type | recipient id | subject key)
```

where the subject key names what the notification is about — `booking:42`, `payment:7`, `daily:2026-11-19`. The column is unique and rows are inserted with `INSERT … ON CONFLICT DO NOTHING`. Handling the same domain event twice (a replayed webhook, a retried job, a second reconciliation pass) therefore produces no second notification.

## Delivery tracking and retries

`notification_deliveries` records `status` (`pending` → `sent` | `failed`), `attempts`, `last_error`, `sent_at`.

`SendNotificationDelivery`:

- returns immediately if the delivery is already `sent`, so a duplicate job run cannot re-send;
- increments `attempts`, sends, marks `sent`;
- on an exception stores `last_error` and rethrows, so the queue retries — 5 tries with 10 s, 1 min, 5 min, 15 min backoff;
- when retries are exhausted, `failed()` marks the delivery `failed`.

A recipient who unlinked Telegram between queueing and sending is skipped rather than retried.

## Operations

- Requires a queue worker and the scheduler (`php artisan schedule:work` or cron).
- Failed deliveries are queryable by `status = 'failed'` with their last error; there is no admin UI for re-sending yet.
