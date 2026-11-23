# Broner

Multi-tenant appointment booking backend with two first-class interfaces — a web application and a Telegram bot (plus Mini App) — over one domain layer, with provider-independent payments (TEZCHECK adapter), a financial ledger, and a shared notification system.

## Requirements

- PHP 8.3+ (developed on 8.4) with `pdo_sqlite` or `pdo_pgsql`, `mbstring`, `openssl`, `curl`
- Composer

Local development uses SQLite. Production is expected to run PostgreSQL; the append-only triggers are written for both.

## Run

```sh
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate
npm install && npm run build   # website assets (or `npm run dev` while working on them)
php artisan serve              # API and website
php artisan queue:work     # Telegram updates, notifications
php artisan schedule:work  # bill recovery, expiry, reconciliation, unpaid-booking release, reminders, attendance, daily report
```

To click through the website locally, seed a demo business: `php artisan db:seed --class=DemoSeeder`, then open `/b/demo` to book and `/staff/login` to sign in as `owner@demo.test`, `manager@demo.test` or `dilnoza@demo.test` (password `password`), or as the platform operator set by `DEMO_ADMIN_EMAIL` and `DEMO_ADMIN_PASSWORD` in `.env`.

`APP_KEY` encrypts provider credentials, bot tokens and checkout URLs. Losing or rotating it without re-encrypting makes them unreadable.

## Test

```sh
php artisan test
```

The suite makes no network calls: provider and Telegram HTTP are faked, and stray requests fail the test.

## Layout

```
app/Domain/
  Shared/          Channel, Money, DomainException
  Tenancy/         Organization, Branch, Membership, Customer
  Booking/         BookingService and models
  Payments/        PaymentService, LedgerService, WebhookProcessor, ReconciliationService
    Gateways/      PaymentGateway contract, Tezcheck adapter, FakeGateway
  Telegram/        Webhook job, BotUpdateHandler, link service, initData validation
  Workforce/       AttendanceService, TaskService, KpiService
  Notifications/   Dispatcher, delivery job, channel senders
  Reporting/       Channel and branch payment reports
app/Http/          REST controllers, webhook controllers, Mini App auth middleware
routes/api.php     All HTTP endpoints
routes/console.php Scheduled commands
```

## Documentation

- Architecture: [channels](docs/architecture/channel-architecture.md) · [Telegram bot](docs/architecture/telegram-bot-architecture.md) · [payments](docs/architecture/payment-architecture.md) · [notifications](docs/architecture/notification-architecture.md)
- Contracts: [payment providers](docs/api/payment-provider-contracts.md) · [Telegram bot](docs/api/telegram-bot-contracts.md)
- Decisions: [ADR-007](docs/adr/ADR-007-payment-provider-abstraction.md) · [ADR-008](docs/adr/ADR-008-telegram-integration.md) · [ADR-009](docs/adr/ADR-009-unified-channel-architecture.md) · [ADR-010](docs/adr/ADR-010-financial-ledger-and-reconciliation.md)

## Status

Backend domain, API, bot, payments, workforce (shifts, attendance, tasks, approvals, feedback, KPI) and notifications are implemented and tested. The website covers public booking, the customer's booking page and the staff workspace; the workspace includes organization administration for owners. Businesses use the platform free or for a monthly price, as the platform operator decides; their customers pay nothing through it (`CUSTOMER_PAYMENTS_ENABLED=false`). Platform operators open businesses, set their plan, record their payments and register Telegram bots at `/platform`; operator access is granted with `php artisan platform:admin <email>`. Neither the TEZCHECK adapter nor the owner's AI query has been run against its live API; each document above says exactly where its boundary is.
