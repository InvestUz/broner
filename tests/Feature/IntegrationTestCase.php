<?php

namespace Tests\Feature;

use App\Domain\Booking\BookingService;
use App\Domain\Booking\Models\Booking;
use App\Domain\Booking\Models\Service;
use App\Domain\Payments\Gateways\FakeGateway;
use App\Domain\Payments\Models\PaymentProviderAccount;
use App\Domain\Shared\Channel;
use App\Domain\Telegram\FakeTelegramClient;
use App\Domain\Telegram\Models\TelegramBot;
use App\Domain\Telegram\TelegramClient;
use App\Domain\Telegram\TelegramLinkService;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Customer;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Models\Organization;
use App\Domain\Tenancy\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Shared world-building for the integration suites. No test reaches the
 * network: HTTP is faked and stray requests fail the test.
 */
abstract class IntegrationTestCase extends TestCase
{
    use RefreshDatabase;

    protected const TEZCHECK = 'api.tezcheck.uz/api/merchant/v1';

    protected const TG_SECRET = 'tg-webhook-secret';

    protected const BOT_TOKEN = '123456:TEST-BOT-TOKEN';

    protected FakeTelegramClient $telegram;

    protected FakeGateway $fakeGateway;

    private int $updateId = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo('2026-11-20 05:00:00'); // 10:00 in Asia/Tashkent
        $this->app->instance(TelegramClient::class, $this->telegram = new FakeTelegramClient);
        $this->fakeGateway = $this->app->make(FakeGateway::class);
    }

    /** An organization with one branch, an owner, a manager, an employee (10% commission) and one service. */
    protected function tenant(string $slug, array $attributes = []): object
    {
        $org = Organization::create(['name' => ucfirst($slug), 'slug' => $slug, 'default_locale' => 'en'] + $attributes);
        $branch = Branch::create(['organization_id' => $org->id, 'name' => "$slug central"]);
        $service = Service::create(['organization_id' => $org->id, 'name' => 'Haircut', 'duration_minutes' => 60, 'price_minor' => 15_000_000, 'deposit_minor' => 5_000_000]);

        return (object) [
            'org' => $org,
            'branch' => $branch,
            'service' => $service,
            'owner' => $this->staff($org, Role::Owner),
            'manager' => $this->staff($org, Role::Manager, $branch),
            'employee' => $this->staff($org, Role::Employee, $branch, 1000),
        ];
    }

    protected function staff(Organization $org, Role $role, ?Branch $branch = null, int $commissionBps = 0): Membership
    {
        return Membership::create([
            'organization_id' => $org->id,
            'user_id' => User::factory()->create()->id,
            'branch_id' => $branch?->id,
            'role' => $role,
            'commission_bps' => $commissionBps,
        ]);
    }

    protected function booking(object $tenant, Channel $channel = Channel::Web, int $hoursFromNow = 24, ?Branch $branch = null, ?Membership $employee = null): Booking
    {
        $customer = Customer::create(['organization_id' => $tenant->org->id, 'name' => 'Customer', 'phone' => '+99890'.random_int(1000000, 9999999), 'email' => 'customer@example.test']);

        return app(BookingService::class)->create(
            $tenant->org, $customer, ($branch ?? $tenant->branch)->id, $tenant->service->id, ($employee ?? $tenant->employee)->id,
            CarbonImmutable::now()->addHours($hoursFromNow), $channel,
        );
    }

    protected function tezcheckAccount(object $tenant, ?Branch $branch = null, array $attributes = []): PaymentProviderAccount
    {
        return PaymentProviderAccount::create($attributes + [
            'organization_id' => $tenant->org->id,
            'branch_id' => $branch?->id,
            'provider' => 'tezcheck',
            'credentials' => ['api_key' => 'tz_key_'.$tenant->org->slug, 'webhook_secrets' => ['whsec_'.$tenant->org->slug]],
            'cash_desk_code' => 'DESK-'.$tenant->org->slug,
        ]);
    }

    protected function fakeAccount(object $tenant): PaymentProviderAccount
    {
        return PaymentProviderAccount::create([
            'organization_id' => $tenant->org->id, 'provider' => 'fake', 'credentials' => ['webhook_secret' => 'fake_secret'],
        ]);
    }

    /** Fake TEZCHECK's POST /bills, answering with the given bill id. */
    protected function fakeTezcheckBill(string $billId = 'link_01TEST', ?string $paymentUrl = null): void
    {
        Http::fake([self::TEZCHECK.'/bills' => Http::response(['data' => [
            'bill' => ['id' => $billId, 'reference' => 'B-1', 'amount_minor' => 0, 'currency' => 'UZS', 'state' => 'active', 'available_until' => now()->addMinutes(30)->toIso8601String()],
            'payment_url' => $paymentUrl ?? "https://tezcheck.uz/pay/$billId",
        ]], 201)]);
    }

    /**
     * Deliver a TEZCHECK webhook, signed the way the documentation describes
     * unless the caller overrides a part to make it invalid.
     *
     * @param  array<string, mixed>  $data  merged into the event's "data" object
     */
    protected function tezcheckWebhook(PaymentProviderAccount $account, array $data, ?string $eventId = null, ?string $secret = null, ?int $timestamp = null, ?string $signature = null): TestResponse
    {
        $state = $data['state'] ?? 'succeeded';
        $body = json_encode([
            'id' => $eventId ?? 'oev_'.bin2hex(random_bytes(8)),
            'type' => "payment.$state",
            'schema_version' => 1,
            'mode' => 'live',
            'data' => $data + ['payment_id' => 'pay_01TEST', 'state' => $state, 'currency' => 'UZS', 'environment' => 'live', 'problem' => null],
        ]);
        $timestamp ??= time();
        $delivery = 'whd_'.bin2hex(random_bytes(6));
        $secret ??= $account->credentials['webhook_secrets'][0];
        $signature ??= 'v1='.hash_hmac('sha256', "{$timestamp}.{$delivery}.{$body}", $secret);

        return $this->call('POST', "/api/webhooks/payments/tezcheck/{$account->public_id}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CHECKOUT_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_CHECKOUT_DELIVERY' => $delivery,
            'HTTP_X_CHECKOUT_SIGNATURE' => $signature,
        ], $body);
    }

    protected function bot(?object $tenant = null, string $username = 'broner_bot'): TelegramBot
    {
        return TelegramBot::create([
            'organization_id' => $tenant?->org->id, 'username' => $username, 'token' => self::BOT_TOKEN, 'webhook_secret' => self::TG_SECRET,
        ]);
    }

    protected function tgText(TelegramBot $bot, int $userId, string $text, ?string $secret = self::TG_SECRET, ?int $updateId = null): TestResponse
    {
        return $this->tgUpdate($bot, $secret, [
            'update_id' => $updateId ?? $this->updateId++,
            'message' => ['message_id' => 1, 'from' => $this->tgUser($userId), 'chat' => ['id' => $userId, 'type' => 'private'], 'text' => $text],
        ]);
    }

    protected function tgTap(TelegramBot $bot, int $userId, string $callbackData): TestResponse
    {
        return $this->tgUpdate($bot, self::TG_SECRET, [
            'update_id' => $this->updateId++,
            'callback_query' => ['id' => 'cb'.$this->updateId, 'from' => $this->tgUser($userId), 'message' => ['chat' => ['id' => $userId, 'type' => 'private']], 'data' => $callbackData],
        ]);
    }

    protected function tgPhoto(TelegramBot $bot, int $userId, string $fileId, ?string $caption = null): TestResponse
    {
        return $this->tgUpdate($bot, self::TG_SECRET, [
            'update_id' => $this->updateId++,
            'message' => array_filter([
                'message_id' => 1, 'from' => $this->tgUser($userId), 'chat' => ['id' => $userId, 'type' => 'private'],
                'photo' => [['file_id' => "$fileId-small"], ['file_id' => $fileId]], 'caption' => $caption,
            ]),
        ]);
    }

    /** Link a staff member's Telegram the real way: one-time token, redeemed in the chat. */
    protected function linkStaff(TelegramBot $bot, Membership $membership, int $telegramUserId): void
    {
        $token = app(TelegramLinkService::class)->issueToken($membership);
        $this->tgText($bot, $telegramUserId, "/start link_$token")->assertOk();
    }

    private function tgUpdate(TelegramBot $bot, ?string $secret, array $update): TestResponse
    {
        return $this->postJson("/api/webhooks/telegram/{$bot->public_id}", $update, $secret === null ? [] : ['X-Telegram-Bot-Api-Secret-Token' => $secret]);
    }

    private function tgUser(int $id): array
    {
        return ['id' => $id, 'is_bot' => false, 'first_name' => 'Ali', 'last_name' => 'Valiyev', 'language_code' => 'en'];
    }

    /** Mini App initData signed exactly as Telegram signs it. */
    protected function initData(int $userId, ?int $authDate = null, string $botToken = self::BOT_TOKEN): string
    {
        $fields = ['auth_date' => (string) ($authDate ?? time()), 'query_id' => 'AAHtest', 'user' => json_encode(['id' => $userId, 'first_name' => 'Ali'])];
        ksort($fields);
        $checkString = implode("\n", array_map(fn ($k, $v) => "$k=$v", array_keys($fields), $fields));
        $fields['hash'] = hash_hmac('sha256', $checkString, hash_hmac('sha256', $botToken, 'WebAppData', true));

        return http_build_query($fields);
    }
}
