# Channel architecture

The product has two first-class interfaces at launch — the web application and the Telegram bot (with its Mini App) — and both are thin. They share one backend, one database, one set of domain services and one authorization model.

## Layers

```mermaid
flowchart TB
    subgraph Interfaces
        WEB[Web frontend<br/>public booking, portals, dashboards]
        TMA[Telegram Mini App]
        BOT[Telegram bot chat]
    end
    subgraph Adapters["Adapters (app/Http, app/Domain/Telegram)"]
        API[REST API v1<br/>BookingApiController, StaffApiController]
        TGW[Telegram webhook → queue → BotUpdateHandler]
        PWH[Payment webhook controller]
    end
    subgraph Domain["Domain services (app/Domain)"]
        BS[BookingService]
        PS[PaymentService]
        NS[NotificationDispatcher]
        RS[ReportService]
        LS[TelegramLinkService]
    end
    DB[(PostgreSQL)]
    PG[Payment gateways<br/>TEZCHECK, …]

    WEB --> API
    TMA --> API
    BOT --> TGW
    API --> BS & PS & RS & LS
    TGW --> BS & PS & RS & LS
    PWH --> PS
    PS --> PG
    BS & PS --> NS
    Domain --> DB
```

The rule that keeps this honest: **an adapter may translate, but it may not decide.** `BotUpdateHandler` holds conversation flow and wording. `BookingApiController` holds request validation and JSON shape. Neither contains a booking rule, a price, a payment state change or a permission check of its own — they call the same service methods with the same arguments. A rule changed in `BookingService` changes on every channel at once, and the test suite proves it by booking through one channel and observing the effect on the other (`TelegramBookingTest::test_a_slot_taken_on_the_web_cannot_be_booked_in_the_bot`).

Business-rule violations are a single exception type, `DomainException`, carrying a stable machine code. The API renders it as `{"error": {"code", "message"}}`; the bot renders it as a translated chat message keyed by the same code.

## The channel value

`App\Domain\Shared\Channel`:

| Value | Produced by | Status |
|---|---|---|
| `web` | Public booking API, staff dashboard | Live |
| `telegram_bot` | Bot conversation | Live |
| `telegram_mini_app` | Mini App API (`/api/v1/tma/…`) | Live |
| `mobile_app` | — | Reserved |
| `external_api` | — | Reserved |
| `physical_pos` | — | Reserved |

The reserved values exist in the enum and in report output today, so adding those interfaces later needs no schema change and no change to reports.

The channel is set by the adapter from **how the request arrived**, never from a field the client sends. A Mini App request is `telegram_mini_app` because it passed initData verification; a client cannot claim a channel.

## What carries a channel

| Record | Column | Meaning |
|---|---|---|
| `bookings` | `channel` | Where the booking was created. Never changes, even if the booking is later rescheduled from another channel. |
| `payments` | `channel` | Where *this payment* was started or recorded. A booking made on the web can be paid from Telegram; the two values differ and both are kept. |

Each of these rows also carries `organization_id`, `branch_id`, `customer_id`, timestamps, and its own public reference (`bookings.reference`, `payments.reference`); payments additionally carry `booking_id` and the provider references. That is the full tracking set from the requirements — organization, branch, customer, employee (`bookings.employee_membership_id`), channel, booking reference, payment reference, timestamps.

Orders (retail-style sales without an appointment) are not modelled yet. When they are, an order gets a `channel` column the same way, and `payments.booking_id` gains a sibling `order_id`; `PaymentService` already treats the booking as optional.

## Channel reporting

`ReportService::channels(org, from, to)` returns, for every channel:

- `bookings`, `cancelled` — activity
- `paid_bookings`, `conversion_bps` — bookings with money captured, and that share of all bookings in basis points
- `gross_minor`, `refunded_minor`, `revenue_minor` — captured payments attributed to the channel the **payment** came through

Exposed at `GET /api/v1/organizations/{org}/reports/channels` (owner, manager) and in the bot as `/report`.

Conversion uses the booking's channel and revenue uses the payment's channel. For most bookings these are the same; where they differ, the report answers "where do bookings come from" and "where does money come in" separately rather than forcing one attribution.

## Adding a channel

1. Add (or un-reserve) the enum case.
2. Write the adapter: authenticate, translate input into service calls, pass the channel.
3. Nothing in `app/Domain/Booking`, `app/Domain/Payments` or reporting changes.

## How the platform earns

Businesses pay the platform; their customers pay nothing through it.

**Customer payments are switched off.** `CUSTOMER_PAYMENTS_ENABLED` (default `false`) decides whether the platform takes money from the businesses' customers at all. Off:

- a booking never asks for a prepayment — a service's deposit is ignored, so the booking is confirmed at once (or waits for a manager, if the business asks for approval);
- online checkout is refused in every channel (`payment.disabled`); the website and the bot show no pay buttons;
- the Admin tab hides the deposit field and the payment-provider accounts.

Staff can still note what a customer paid at the desk, which is what the takings, commission and "money to return" figures are built from. The checkout code, the TEZCHECK adapter and their tests remain in the codebase and run with the switch on; nothing else needs to change to bring them back.

**Subscription.** The platform operator sets each business to one of two plans in the Super Admin panel (`SubscriptionService`):

| Plan | Meaning |
|---|---|
| `free` | The business uses the platform at no charge. It is never suspended |
| `paid` | A monthly price. The operator records each payment received (amount, months, how it was paid); the months are added after what is already paid, or from today if the paid period had lapsed |

A paid business whose paid period ended more than `BILLING_GRACE_DAYS` (3) days ago is **suspended**: it takes no new bookings in any channel (`organization.suspended`), its booking page says so, and its staff see why when they sign in. Nothing is deleted, existing bookings stay, and staff can still work. It resumes as soon as a payment is recorded. Owners see their plan, paid-until date and payment history in the Admin tab.

**Paying online.** When the platform has its own provider account (`BILLING_PROVIDER=tezcheck`, `BILLING_API_KEY`, `BILLING_WEBHOOK_SECRET`; see `config/billing.php`), an owner can pay for 1, 3, 6 or 12 months from the Admin tab (`SubscriptionCheckout`). The money goes to the platform's account, never to a tenant's.

- `POST organizations/{org}/admin/subscription/checkout` creates a `subscription_invoices` row and a bill at the provider, and answers with the provider's checkout address. An open invoice for the same months is reused.
- The paid period is extended only when the provider says the invoice is paid: by its signed notice to `POST /api/webhooks/platform-payments`, when the owner's Admin tab is loaded (the server asks the provider about open invoices), or by `subscriptions:reconcile` every ten minutes. Returning from checkout changes nothing by itself.
- Applying is idempotent: a paid invoice extends the period once, however many times it is reported. A payment whose amount does not match the invoice, or test money on a live account, is held with a `review_reason` and extends nothing.

Without a provider account, owners are told to contact the platform, and the operator records the payment by hand. There are no invoices as documents and no reminder before the paid period ends. The online path has been exercised only against the built-in fake provider, not against TEZCHECK.

## Process rules every channel gets

These live in the domain services, so the website, the bot and the Mini App cannot differ on them.

| Rule | Where | Detail |
|---|---|---|
| Only offered times can be booked | `BookingService` | A start time must be one `availableSlots` could offer: on the service's grid from opening time, ending by closing time, inside the employee's shifts when shifts are planned that day, and at most `BOOKING_MAX_DAYS_AHEAD` (90) days ahead. Only employees can be booked. Otherwise `booking.outside_hours` / `booking.too_far_ahead` |
| An unpaid booking gives its time back | `UnpaidBookingReleaser`, `bookings:release-unpaid` every 5 min | A booking that needs a prepayment and has none after `BOOKING_UNPAID_HOLD_MINUTES` (30) is cancelled; so is any still-unconfirmed booking when its time arrives. The open checkout is cancelled at the provider first; if the provider says it is paid or being paid, the booking is kept |
| Money on a cancelled booking is visible until returned | `GET organizations/{org}/refunds-due`, Money tab | Cancelling never moves money. Owners and managers see each payment still held and record its return; an online refund stays listed until the provider confirms it. Commission is recalculated on what the business keeps |
| A web customer can be reached | `BookingApiController::store` | The booking form takes an optional email. It is only ever added to a customer, never replaced, because the phone number is unverified. Confirmation and reminder messages carry the customer's booking link |
| A forgotten check-out does not block the next day | `AttendanceService::closeForgotten`, `attendance:close-forgotten` every 15 min | An open check-in is closed at the shift's end after `WORKFORCE_AUTO_CHECKOUT_AFTER_MINUTES` (180), or at once when the same person checks in again, and marked `auto_checked_out` |

Known gaps in the process: there is no "did not come" status, so past confirmed bookings stay confirmed; a day off cannot be told from a day with no shifts planned; customers without Telegram or an email still receive nothing (no SMS provider is connected); a visit can be completed with money owed and there is no list of such debts; the platform fee is not returned when a payment is refunded.

## Web frontend

The website is Blade shells plus small ES modules (`resources/js`), styled with Tailwind. A page renders no business data itself; its script calls the REST API, so it runs through the same services as the bot.

| Page | Route | Script | API it uses |
|---|---|---|---|
| Business profile, catalog and booking | `/b/{org}` | `business.js` | `public/{org}/catalog`, `slots`, `bookings` |
| The customer's page for one booking: status, pay, cancel, rate | `/booking/{reference}` | `booking.js` | `public/bookings/{reference}` and its `payments`, `cancel`, `feedback` |
| Staff sign-in | `/staff/login` | — | session login (5 attempts per email and address, then a lockout) |
| Staff workspace | `/staff/{org}` | `staff.js`, `admin.js` | `organizations/{org}/…` |
| Change own password | `/staff/password` | — | form post |
| Super Admin | `/platform` | `platform.js` | `platform/…` |

The workspace lays itself out by role. Everyone gets their day (visits, check-in and check-out, shifts), tasks and reports, their own results, and Telegram linking. Managers and owners also get bookings awaiting approval, team attendance, shift planning, task assignment, recording a payment taken at the desk, team results, and the channel and branch payment reports. Owners also get the Admin tab.

**Look and brand.** The pages follow the design rules of taste-skill (github.com/Leonxlnx/taste-skill, MIT) for a software product, applied by hand in `resources/css/app.css` — its node scripts (deal, gate, checker) target static marketing pages and are not run here. What that means in practice: one near-black ink and one brand accent (`#0b7a5c`) on neutral grounds; Onest as the only typeface, loaded with Latin, extended Latin and Cyrillic; 16px reading text, nothing under 13px, labels in sentence case, and no figure larger than the page heading; hairlines instead of resting shadows; 44px buttons and 48px fields; one filled button per screen, secondary actions as outlined buttons or text links; a 2px focus ring; tabs as an ink pill that slides; motion only on transform and opacity (150ms in, 120ms out, 90ms press) and only on hover, press and a one-time hero entrance; nothing moves on scroll. Status badges are neutral with a coloured dot. Interface icons are Lucide glyphs in ink; no drawn look-alikes of brand logos. The logo is the `<x-logo />` component (`public/brand/broner-mark.svg`, also the favicon); its wordmark hides below 460px so the header fits a phone.

**Languages.** The website is in Uzbek, Russian and English. `SetLocale` picks the language: the visitor's choice from the header switcher (`/locale/{uz|ru|en}`, kept in a cookie), otherwise the best match for the browser's languages, otherwise Uzbek. Text is translated the Laravel JSON way — the English sentence is the key — from `lang/uz.json` and `lang/ru.json`. Blade uses `__()`; the page scripts get the same dictionary and use `t()` from `lib.js`, which also translates the messages the API sends back when the dictionary knows them. A sentence with no translation is shown in English. Dates follow the language; Uzbek day and month names are spelled out in `lib.js` because browsers do not ship them. Names of services, places and people are data and are shown as entered.

**Components.** The shared components follow shadcn/ui (MIT) — sizes, radii, borders, focus rings, segmented tabs — written as plain CSS in `app.css`, because the pages are Blade and plain modules rather than React. Icons are Lucide (ISC), kept once in `resources/icons.json` and drawn by `<x-icon>` in Blade and `icon()` in the scripts. No package was added for either.

Three rules the pages follow:

- **Sign-in is a session.** `statefulApi()` lets the pages call the API with the session cookie and a CSRF token. No API token is stored in the browser. Mobile or third-party clients still use Sanctum bearer tokens.
- **The role shown is not the permission.** The page hides what a role cannot use, and the API checks the membership again on every call.
- **Returning from checkout changes nothing.** `/booking/{reference}?checkout=1` only re-reads the booking until the server, told by the provider's webhook or by reconciliation, reports the payment.

Times are shown in the organization's time zone, whatever the browser's zone is. Money is formatted from integer minor units.

## Bookings made and changed by staff

| Action | Where | Who |
|---|---|---|
| Book for a customer who phoned or walked in | Today tab, "New booking"; `POST organizations/{org}/bookings` | An employee for themselves; a manager for their branch; an owner for anyone. Recorded with channel `physical_pos`. The customer is found or created by phone. A manager's or owner's own booking skips the approval queue |
| Move a booking | "Move" on a visit; `POST organizations/{org}/bookings/{ref}/reschedule` | The assigned employee, or whoever manages the branch |
| Cancel a booking | "Cancel" on a visit; `POST organizations/{org}/bookings/{ref}/cancel` | Same |
| Customer moves their own booking | "Change time" on the booking page; `POST public/bookings/{ref}/reschedule` | Anyone with the booking link, until the visit starts |

All of them go through `BookingService`, so the offered-times rule, double-booking protection and tenant isolation are the same as for online bookings.

## Forgotten passwords

There is no self-service reset by email yet. Instead:

- an owner gives a staff member a new temporary password from Admin → Staff ("Give a new password"); refused for an account that also works for another business;
- the platform operator gives an owner a new temporary password from the business's entry on `/platform`.

The new password is shown once, and the person is signed out everywhere (API tokens and web sessions).

## Industry templates

`IndustryTemplates` holds eight starting points: barbershop, beauty salon, medical clinic, dental clinic, massage and spa, fitness and coaching, car service and wash, tutoring and courses. Each gives usual opening hours and three to five usual services with lengths and example prices, named in Uzbek, Russian and English.

| Where | What happens |
|---|---|
| Home page | Eight cards, one per industry, with example services and hours, in the visitor's language |
| Super Admin, "Open a business" | An optional template: the business opens with a first place and the template's services |
| Admin, business with no services | A grid of the eight templates; "Use this template" fills them in |
| Admin, Services | "Add services from a template" adds the ones the business does not have yet |

Applying a template only adds: a first place when there is none, and services whose name is not already there. Nothing the owner has is changed or removed. Services are created in the business's default language, and the Admin preview shows them in that language. The prices are rough examples in UZS, not market data; the screens say so, and the owner is expected to change them. The template a business started from is kept in `organizations.industry`.

## Organization administration

The Admin tab reads and writes `organizations/{org}/admin` (`AdministrationApiController`), for active owners of that organization only.

| Area | What an owner can do | Rules |
|---|---|---|
| Business | Name, time zone, default language, whether a manager approves bookings | The slug, and so the booking page address, does not change |
| Places | Add, edit, close | A closed place leaves the booking page; its history stays |
| Services | Add, edit, stop offering | The deposit cannot exceed the price; amounts are integer minor units |
| Staff | Add a person, change role, place and commission, remove | An employee must have a place. There is always at least one active owner. Removing someone also revokes their Telegram link |
| Online payments | Connect a TEZCHECK account for all places or one, rotate its secrets, switch it off | One active account per scope. Secrets are write-only: stored encrypted, never returned. The screen shows the webhook address to register with the provider |
| Notifications | Switch each event on or off per channel | Takes effect on the next notification |

Adding a person who has no account creates one with a random temporary password, returned in that one response for the owner to pass on; the person changes it at `/staff/password`. Adding someone who already has an account only adds the membership and leaves their password alone. No email is sent in either case.

Rotating a webhook secret keeps the previous one valid as well, so deliveries signed with either verify while the provider's dashboard is being updated. Only the two most recent are kept.

## Super Admin

`/platform` and `/api/v1/platform` are for platform operators: accounts with `users.is_platform_admin`. Everyone else, a business owner included, gets "not found".

Operator access is granted only from the command line, never through the website or the API:

```sh
php artisan platform:admin someone@example.com            # grant
php artisan platform:admin someone@example.com --revoke   # take away
```

| Area | What an operator can do | Rules |
|---|---|---|
| Businesses | See every business with its number of places, staff and bookings; open a new one with its first owner; set its plan and record what it paid | The short name is lowercase letters, digits and hyphens, unique, and not one of the website's own addresses. The owner gets a temporary password the same way staff added by an owner do |
| Platform fee (only while customer payments are on) | Set it per business, as a percentage of each online payment | Stored in basis points; charged on online payments only, never on cash or terminal payments taken at the desk; applied when a payment succeeds, so earlier payments keep the fee they were settled with |
| Telegram bots | Add a shared bot or a bot for one business, connect it to Telegram, switch it on or off | One active bot per scope. The token is write-only and stored encrypted. "Connect" generates a new webhook secret and calls Telegram `setWebhook`; if Telegram refuses, the previous secret is kept |

The panel does not look inside a tenant: no customers, bookings or payments are listed. It has no way to suspend or delete a business.

## Scope of this codebase today

Implemented: the shared domain layer (tenancy, booking, payments, workforce, notifications, reporting), the REST API, the Telegram bot and Mini App adapters, and the web pages listed above, including organization administration and the Super Admin panel.

Not implemented on the web: suspending or deleting a business by hand, refunds and reconciliation screens (their API exists), notification template editing, charts on the analytics views, and password reset by email. Laravel's own validation messages (for example a malformed email) are still in English in every language. The pages have been checked by hand against the demo business (`php artisan db:seed --class=DemoSeeder`), not with automated browser tests.
