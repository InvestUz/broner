<?php

namespace Tests\Feature;

use App\Domain\Booking\BookingStatus;
use App\Domain\Shared\Channel;
use App\Domain\Telegram\Models\TelegramChat;
use App\Domain\Telegram\Models\TelegramLinkToken;
use App\Domain\Telegram\Models\TelegramStaffLink;
use App\Domain\Telegram\TelegramLinkService;
use App\Domain\Tenancy\Models\Customer;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

class TelegramSecurityTest extends IntegrationTestCase
{
    private const USER = 700001;

    private const OTHER_USER = 700002;

    private const NOT_STAFF = 'This command is available to linked staff accounts only.';

    // ---- webhook authentication ---------------------------------------

    public function test_webhook_rejects_a_missing_or_wrong_secret_token(): void
    {
        $bot = $this->bot($this->tenant('alpha'));

        $this->tgText($bot, self::USER, '/start', secret: 'wrong')->assertUnauthorized();
        $this->tgText($bot, self::USER, '/start', secret: null)->assertUnauthorized();
        $this->postJson('/api/webhooks/telegram/'.Str::uuid(), ['update_id' => 1], ['X-Telegram-Bot-Api-Secret-Token' => self::TG_SECRET])->assertUnauthorized();

        $this->assertSame([], $this->telegram->sent);
        $this->assertDatabaseCount('telegram_chats', 0);
    }

    public function test_a_redelivered_update_is_processed_once(): void
    {
        $bot = $this->bot($this->tenant('alpha'));

        $this->tgText($bot, self::USER, '/start', updateId: 77)->assertOk();
        $this->tgText($bot, self::USER, '/start', updateId: 77)->assertOk();

        $this->assertCount(1, $this->telegram->sent);
    }

    // ---- account linking ----------------------------------------------

    public function test_staff_link_their_telegram_with_a_one_time_token(): void
    {
        $t = $this->tenant('alpha');
        $bot = $this->bot($t);

        // Before linking, knowing the bot is not enough to act as staff.
        $this->tgText($bot, self::USER, '/today');
        $this->assertSame(self::NOT_STAFF, $this->telegram->last(self::USER)['text']);

        Sanctum::actingAs($t->employee->user);
        $response = $this->postJson('/api/v1/organizations/alpha/telegram/link-tokens')->assertCreated();
        $token = $response->json('token');
        $this->assertSame("https://t.me/broner_bot?start=link_$token", $response->json('deep_link'));
        $this->assertDatabaseMissing('telegram_link_tokens', ['token_hash' => $token]); // only a hash is stored

        $this->tgText($bot, self::USER, "/start link_$token");
        $this->assertStringContainsString('linked to Alpha as employee', $this->telegram->last(self::USER)['text']);
        $this->tgText($bot, self::USER, '/today');
        $this->assertSame('No appointments today.', $this->telegram->last(self::USER)['text']);

        // The token is single-use: a second Telegram account cannot ride on it.
        $this->tgText($bot, self::OTHER_USER, "/start link_$token");
        $this->assertStringContainsString('invalid or has expired', $this->telegram->last(self::OTHER_USER)['text']);
        $this->assertSame(1, TelegramStaffLink::count());
    }

    public function test_an_expired_link_token_is_rejected(): void
    {
        $t = $this->tenant('alpha');
        $bot = $this->bot($t);
        $token = app(TelegramLinkService::class)->issueToken($t->employee);

        $this->travel(11)->minutes();
        $this->tgText($bot, self::USER, "/start link_$token");

        $this->assertStringContainsString('invalid or has expired', $this->telegram->last(self::USER)['text']);
        $this->assertSame(0, TelegramStaffLink::count());
    }

    public function test_revocation_takes_effect_immediately_and_relinking_works(): void
    {
        $t = $this->tenant('alpha');
        $bot = $this->bot($t);
        $this->link($bot, $t->manager, self::USER);
        $this->tgText($bot, self::USER, '/report');
        $this->assertStringContainsString('Today by channel', $this->telegram->last(self::USER)['text']);

        Sanctum::actingAs($t->manager->user);
        $this->deleteJson('/api/v1/organizations/alpha/telegram/link')->assertOk()->assertJsonPath('revoked', 1);
        $this->tgText($bot, self::USER, '/report');
        $this->assertSame(self::NOT_STAFF, $this->telegram->last(self::USER)['text']);

        // Re-link, then deactivate the membership itself: access goes with it.
        $this->link($bot, $t->manager, self::USER);
        $this->tgText($bot, self::USER, '/report');
        $this->assertStringContainsString('Today by channel', $this->telegram->last(self::USER)['text']);
        $t->manager->update(['is_active' => false]);
        $this->tgText($bot, self::USER, '/report');
        $this->assertSame(self::NOT_STAFF, $this->telegram->last(self::USER)['text']);
    }

    public function test_employees_cannot_use_manager_commands(): void
    {
        $t = $this->tenant('alpha');
        $bot = $this->bot($t);
        $this->link($bot, $t->employee, self::USER);

        $this->tgText($bot, self::USER, '/report');

        $this->assertSame(self::NOT_STAFF, $this->telegram->last(self::USER)['text']);
    }

    // ---- cross-tenant isolation ---------------------------------------

    public function test_tenant_bots_never_reach_into_another_tenant(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');
        $alphaBot = $this->bot($alpha, 'alpha_bot');
        $betaBot = $this->bot($beta, 'beta_bot');
        $betaBooking = $this->booking($beta);
        $this->fakeAccount($beta);

        // A deep-link payload cannot retarget a tenant's own bot.
        $this->tgText($alphaBot, self::USER, '/start org_beta');
        $this->assertStringContainsString('Welcome to Alpha', $this->telegram->last(self::USER)['text']);
        $this->assertSame(0, Customer::where('organization_id', $beta->org->id)->whereNotNull('telegram_user_id')->count());

        // Ids from another tenant in button payloads are not found.
        $this->tgTap($alphaBot, self::USER, "svc:{$beta->service->id}");
        $this->assertStringContainsString('not available', $this->telegram->last(self::USER)['text']);
        $this->assertNull(TelegramChat::sole()->recall('service_id'));

        $this->tgTap($alphaBot, self::USER, "cancel:{$betaBooking->id}");
        $this->assertSame('Booking not found.', $this->telegram->last(self::USER)['text']);
        $this->assertSame(BookingStatus::Pending, $betaBooking->refresh()->status);

        $this->tgTap($alphaBot, self::USER, "pay:{$betaBooking->id}:f");
        $this->assertSame('Booking not found.', $this->telegram->last(self::USER)['text']);
        $this->assertDatabaseCount('payments', 0);

        // Alpha's owner, linked on Alpha's bot, is nobody on Beta's bot.
        $this->link($alphaBot, $alpha->owner, self::USER);
        $this->tgText($betaBot, self::USER, '/report');
        $this->assertSame(self::NOT_STAFF, $this->telegram->last(self::USER)['text']);

        // And Alpha's link token cannot be redeemed on Beta's bot.
        $token = app(TelegramLinkService::class)->issueToken($alpha->manager);
        $this->tgText($betaBot, self::OTHER_USER, "/start link_$token");
        $this->assertStringContainsString('invalid or has expired', $this->telegram->last(self::OTHER_USER)['text']);
        $this->assertNull(TelegramLinkToken::where('membership_id', $alpha->manager->id)->sole()->used_at);
    }

    public function test_the_shared_bot_keeps_tenants_apart(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');
        $shared = $this->bot(null, 'broner_bot');

        // Without a tenant context the shared bot does nothing tenant-specific.
        $this->tgText($shared, self::USER, '/start');
        $this->assertStringContainsString('Open the booking link', $this->telegram->last(self::USER)['text']);
        $this->assertDatabaseCount('customers', 0);

        $this->tgText($shared, self::USER, '/start org_alpha');
        $this->assertStringContainsString('Welcome to Alpha', $this->telegram->last(self::USER)['text']);
        $this->tgTap($shared, self::USER, "svc:{$beta->service->id}"); // Beta's service while "in" Alpha
        $this->assertStringContainsString('not available', $this->telegram->last(self::USER)['text']);

        // The same person is a separate customer record in each tenant.
        $this->tgText($shared, self::USER, '/start org_beta');
        $this->assertSame(1, Customer::where('organization_id', $alpha->org->id)->where('telegram_user_id', self::USER)->count());
        $this->assertSame(1, Customer::where('organization_id', $beta->org->id)->where('telegram_user_id', self::USER)->count());

        // Alpha's owner sees Alpha's numbers only, even while Beta is busy.
        $this->booking($beta, Channel::Web);
        $this->link($shared, $alpha->owner, self::OTHER_USER);
        $this->tgText($shared, self::OTHER_USER, '/report');
        $this->assertStringContainsString('No activity yet.', $this->telegram->last(self::OTHER_USER)['text']);
    }

    // ---- Mini App ------------------------------------------------------

    public function test_mini_app_requests_require_valid_init_data(): void
    {
        $t = $this->tenant('alpha');
        $bot = $this->bot($t);
        $url = "/api/v1/tma/{$bot->public_id}/alpha/catalog";

        $this->getJson($url)->assertUnauthorized();
        $this->getJson($url, ['Authorization' => 'tma '.$this->initData(777)])->assertOk()->assertJsonPath('organization.slug', 'alpha');

        // Signed with a different bot token.
        $this->getJson($url, ['Authorization' => 'tma '.$this->initData(777, botToken: '999:OTHER')])
            ->assertUnauthorized()->assertJsonPath('error.code', 'telegram.init_data_invalid');
        // Authentic but old.
        $this->getJson($url, ['Authorization' => 'tma '.$this->initData(777, authDate: time() - 7200)])
            ->assertUnauthorized()->assertJsonPath('error.code', 'telegram.init_data_expired');
        // Authentic data with the user swapped afterwards.
        $tampered = str_replace('777', '778', $this->initData(777));
        $this->getJson($url, ['Authorization' => "tma $tampered"])->assertUnauthorized();
    }

    public function test_mini_app_booking_uses_the_verified_identity_and_its_own_channel(): void
    {
        $t = $this->tenant('alpha');
        $this->fakeAccount($t);
        $bot = $this->bot($t);
        $auth = ['Authorization' => 'tma '.$this->initData(777)];

        $booking = $this->postJson("/api/v1/tma/{$bot->public_id}/alpha/bookings", [
            'branch_id' => $t->branch->id, 'service_id' => $t->service->id, 'employee_id' => $t->employee->id, 'starts_at' => '2026-11-21T06:00:00Z',
        ], $auth)->assertCreated()->assertJsonPath('booking.channel', 'telegram_mini_app')->json('booking');
        $this->assertDatabaseHas('customers', ['organization_id' => $t->org->id, 'telegram_user_id' => 777]);

        // Another Telegram user cannot start a payment for it.
        $this->postJson("/api/v1/tma/{$bot->public_id}/bookings/{$booking['reference']}/payments", ['purpose' => 'full'], ['Authorization' => 'tma '.$this->initData(888)])
            ->assertNotFound();
        $this->postJson("/api/v1/tma/{$bot->public_id}/bookings/{$booking['reference']}/payments", ['purpose' => 'full'], $auth)
            ->assertCreated()->assertJsonPath('payment.amount_minor', 15_000_000);
        $this->assertDatabaseHas('payments', ['channel' => 'telegram_mini_app']);
    }

    private function link($bot, $membership, int $telegramUserId): void
    {
        $token = app(TelegramLinkService::class)->issueToken($membership);
        $this->tgText($bot, $telegramUserId, "/start link_$token")->assertOk();
    }
}
