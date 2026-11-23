# Telegram bot contracts

## Inbound webhook

```
POST /api/webhooks/telegram/{bot public id}
X-Telegram-Bot-Api-Secret-Token: <telegram_bots.webhook_secret>
Content-Type: application/json

<Telegram Update object>
```

| Response | When |
|---|---|
| `200 {"ok": true}` | Authenticated — whether new, a redelivery, or an update type we ignore |
| `401` | Unknown or inactive bot, missing or wrong secret token |

Register with Telegram:

```
setWebhook(
  url            = https://<host>/api/webhooks/telegram/<public_id>,
  secret_token   = <webhook_secret>,
  allowed_updates = ["message", "callback_query"]
)
```

Only `message` (text, private chat) and `callback_query` are processed. Each `update_id` is processed once per bot.

## Deep links

| Link | Effect |
|---|---|
| `https://t.me/<bot>?start=org_<organization slug>` | Shared bot only: enter that organization's booking flow |
| `https://t.me/<bot>?start=link_<token>` | Redeem a one-time staff link token (40 chars, 10 minutes, single use) |

Telegram limits the start parameter to 64 characters of `A–Z a–z 0–9 _ -`; both forms fit.

## Commands

| Command | Who | Result |
|---|---|---|
| `/start` | Anyone | Main menu for the current organization |
| any other text | Anyone | Main menu |
| `/today` | Linked staff | Today's appointments — own (employee), branch (manager), all (owner) |
| `/report` | Linked owner or manager | Today's bookings and revenue by channel |
| `/help` | Anyone | Commands available to the caller's role |
| `/schedule` | Linked staff | Own shifts for the next 7 days |
| `/checkin`, `/checkout` | Linked staff | Record attendance; a check-in attaches to the current shift and records minutes late |
| `/tasks` | Linked staff | Open tasks — own (employee), branch (manager), all (owner) — with action buttons |
| `/kpi` | Linked staff | Own results, month to date |
| `/assign` | Linked owner or manager | Pick an employee, then send the task as the next message |
| `/attendance` | Linked owner or manager | Today's shifts with present / late / absent / expected |
| `/summary` | Linked owner or manager | Today's appointments, attendance, tasks and payments |
| `/branches` | Linked owner or manager | Today's gross and net by branch |
| `/team` | Linked owner or manager | Each employee's results, month to date |
| `/ask <question>` | Linked owner | Question about the organization's last 30 days of figures, answered by Claude; replies "not set up" when no API key is configured |
| `/unlink` | Anyone | Revoke the staff link and stop customer notifications for this organization |

Staff commands from an unlinked account get "This command is available to linked staff accounts only."

## Callback data

All payloads are ≤ 64 bytes. Ids are re-resolved inside the chat's organization (and, for bookings, the chat's customer) on every tap.

| Pattern | Step |
|---|---|
| `book` | List services |
| `svc:<service id>` | Choose service → list branches |
| `br:<branch id>` | Choose branch → list employees |
| `emp:<membership id>` | Choose employee → list the next 7 days |
| `day:<YYYY-MM-DD>` | Choose day (organization time zone) → list free slots |
| `slot:<HHMM>` | Choose time → create the booking, or finish a reschedule |
| `pay:<booking id>:f` | Pay the outstanding amount |
| `pay:<booking id>:d` | Pay the deposit |
| `my` | List upcoming bookings |
| `rs:<booking id>` | Start rescheduling |
| `cancel:<booking id>` | Cancel the booking |
| `fb:<booking id>:<1-5>` | Customer: rate a completed visit; the next message is taken as the comment |
| `ap:<booking id>` / `rj:<booking id>` | Manager or owner: approve or reject a booking awaiting approval |
| `done:<booking id>` | Staff: mark a confirmed visit completed |
| `tk:<task id>:s` / `:d` / `:c` | Start or finish a task (assignee), cancel it (manager) |
| `rep:<task id>` | Assignee: the next message — text, or a photo with a caption — becomes a report |
| `as:<membership id>` | Manager or owner: choose who a new task is for |

Staff payloads are resolved inside the organization of the caller's staff link; a booking or task id from another tenant is "not found".

## Workforce API (web)

Sanctum bearer token; all under `/api/v1/organizations/{org slug}`. The same services as the bot commands above.

| Endpoint | Who | Purpose |
|---|---|---|
| `POST shifts` | Owner, manager of the branch | Body: `membership_id`, `branch_id`, `starts_at`, `ends_at` |
| `GET me/shifts` | Any staff | Own upcoming shifts |
| `POST attendance/check-in`, `POST attendance/check-out` | Any staff | Own attendance |
| `GET attendance/today` | Owner, manager | Today's shifts with state |
| `GET tasks` | Any staff | Open tasks in the caller's scope |
| `POST tasks` | Owner, manager of the assignee's branch | Body: `assignee_membership_id`, `title`, `description`, `due_at` |
| `POST tasks/{id}/status` | Assignee (`in_progress`, `done`), manager (`cancelled`) | |
| `POST tasks/{id}/reports` | Assignee | Body: `text` |
| `GET appointments` | Any staff | Optional `date` (`YYYY-MM-DD`, organization time zone; default today). `appointments`: that day's visits in the caller's scope — own (employee), branch (manager), all (owner). `awaiting_approval`: upcoming bookings the caller may approve; empty for employees |
| `POST bookings/{reference}/decision` | Owner, manager of the branch | Body: `decision` = `approve` \| `reject` |
| `POST bookings/{reference}/complete` | Assigned employee, owner, manager of the branch | |
| `GET me/kpi`, `GET reports/team` | Any staff / owner, manager | Optional `from`, `to` |

Customers leave feedback without signing in: `POST /api/v1/public/bookings/{reference}/feedback` with `rating` (1–5) and optional `comment`, once the visit is completed.

Anything else returns the main menu.

## Outbound messages

`TelegramClient::sendMessage(bot, chatId, text, inlineKeyboard)` → Bot API `sendMessage`. Buttons are either `{text, callback_data}` or, for payment links, `{text, url}`. Wording comes from `lang/{uz,ru,en}/bot.php`.

## Staff linking API

Requires a Sanctum bearer token for a user with an active membership in the organization.

```
POST /api/v1/organizations/{org slug}/telegram/link-tokens
→ 201 { "token": "…", "expires_in_seconds": 600, "deep_link": "https://t.me/<bot>?start=link_…" }

DELETE /api/v1/organizations/{org slug}/telegram/link
→ 200 { "revoked": 1 }
```

The token is returned once; only its hash is stored. `deep_link` is null if no bot serves the organization.

## Mini App API

Same resources as the public web API, authenticated with verified initData. The client sends the raw `Telegram.WebApp.initData` string on every request:

```
Authorization: tma <initData>
```

| Endpoint | Purpose |
|---|---|
| `GET  /api/v1/tma/{bot}/{org}/catalog` | Branches, services, employees |
| `GET  /api/v1/tma/{bot}/{org}/slots?branch_id&service_id&employee_id&date` | Free slots (ISO 8601, UTC) |
| `POST /api/v1/tma/{bot}/{org}/bookings` | Body: `branch_id`, `service_id`, `employee_id`, `starts_at`. The customer is the verified Telegram user |
| `POST /api/v1/tma/{bot}/bookings/{reference}/payments` | Body: `purpose` (`full` \| `deposit` \| `partial`), `amount_minor` for partial, `return_url`. Only for the caller's own booking |

`{bot}` is the bot's public UUID; `{org}` the organization slug.

| Error | Status | Meaning |
|---|---|---|
| `telegram.init_data_invalid` | 401 | Header missing, malformed, or the hash does not verify against this bot's token |
| `telegram.init_data_expired` | 401 | `auth_date` older than `TELEGRAM_INIT_DATA_MAX_AGE` (default 3600 s) |
| `booking.not_found` | 404 | Including a booking that belongs to another Telegram user |

Bookings and payments created here are recorded with channel `telegram_mini_app`.

## Error shape (all API errors raised by business rules)

```json
{ "error": { "code": "booking.slot_taken", "message": "This time slot is no longer available." } }
```

## Public web API (for comparison)

The web frontend uses the same controller actions without the bot segment and identifies a guest customer by `name` and `phone`:

`GET /api/v1/public/{org}/catalog`, `GET …/slots`, `POST …/bookings`, `GET /api/v1/public/bookings/{reference}`, `POST …/bookings/{reference}/cancel`, `POST …/bookings/{reference}/payments`, `GET /api/v1/public/payments/{reference}` (read-only status).
