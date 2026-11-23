<?php

namespace Tests\Feature;

use App\Domain\Telegram\Models\TelegramBot;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Models\Organization;
use App\Domain\Tenancy\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

/** The Super Admin panel: who may reach it, opening businesses, platform fees and Telegram bots. */
class PlatformAdminTest extends IntegrationTestCase
{
    private const API = '/api/v1/platform';

    private const BUSINESS = ['name' => 'Gamma Spa', 'slug' => 'gamma-spa', 'owner_name' => 'Gulnora', 'owner_email' => 'Gulnora@Example.test', 'timezone' => 'Asia/Tashkent', 'default_locale' => 'uz'];

    private const BOT = ['organization_id' => null, 'username' => 'gamma_spa_bot', 'token' => '987654321:AAH-abcdefghijklmnopqrstuvwxyz012345'];

    private function operator(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['is_platform_admin' => true])->save();

        return $user;
    }

    public function test_the_panel_does_not_exist_for_anyone_but_platform_operators(): void
    {
        $t = $this->tenant('alpha');
        $this->withoutVite();

        $this->getJson(self::API)->assertUnauthorized();
        $this->get('/platform')->assertRedirect('/staff/login');

        // Even the owner of a business is not an operator of the platform.
        Sanctum::actingAs($t->owner->user);
        $this->getJson(self::API)->assertNotFound();
        $this->postJson(self::API.'/organizations', self::BUSINESS)->assertNotFound();
        $this->patchJson(self::API."/organizations/{$t->org->id}", ['platform_fee_bps' => 0])->assertNotFound();
        $this->postJson(self::API.'/bots', self::BOT)->assertNotFound();
        $this->actingAs($t->owner->user)->get('/platform')->assertNotFound();

        $this->assertSame(1, Organization::count());
        $this->assertSame(0, TelegramBot::count());

        $this->actingAs($this->operator())->get('/platform')->assertOk();
    }

    public function test_operator_access_cannot_be_set_through_a_request_only_from_the_command_line(): void
    {
        $t = $this->tenant('alpha');
        $user = $t->owner->user;

        $user->update(['is_platform_admin' => true]); // mass assignment, as a request payload would arrive
        $this->assertFalse($user->refresh()->is_platform_admin);

        $this->artisan('platform:admin', ['email' => $user->email])->assertSuccessful();
        $this->assertTrue($user->refresh()->is_platform_admin);

        $this->artisan('platform:admin', ['email' => $user->email, '--revoke' => true])->assertSuccessful();
        $this->assertFalse($user->refresh()->is_platform_admin);

        $this->artisan('platform:admin', ['email' => 'nobody@example.test'])->assertFailed();
    }

    public function test_opening_a_business_creates_it_with_its_first_owner(): void
    {
        Sanctum::actingAs($this->operator());

        $response = $this->postJson(self::API.'/organizations', self::BUSINESS)->assertCreated()
            ->assertJsonPath('organization.slug', 'gamma-spa')
            ->assertJsonPath('owner_email', 'gulnora@example.test');

        $org = Organization::where('slug', 'gamma-spa')->sole();
        $owner = Membership::where('organization_id', $org->id)->sole();
        $this->assertSame(Role::Owner, $owner->role);
        $this->assertTrue(Hash::check($response->json('temporary_password'), $owner->user->password));
        $this->assertSame(0, $org->platform_fee_bps);

        // The new owner can administer their business straight away, and the booking page exists.
        Sanctum::actingAs($owner->user);
        $this->getJson('/api/v1/organizations/gamma-spa/admin')->assertOk();
        $this->getJson('/api/v1/public/gamma-spa/catalog')->assertOk();
    }

    public function test_a_taken_reserved_or_malformed_short_name_is_refused_and_nothing_is_left_behind(): void
    {
        $this->tenant('alpha');
        Sanctum::actingAs($this->operator());
        $usersBefore = User::count();

        $this->postJson(self::API.'/organizations', ['slug' => 'alpha'] + self::BUSINESS)->assertStatus(422)->assertJsonPath('error.code', 'organization.slug_taken');
        $this->postJson(self::API.'/organizations', ['slug' => 'login'] + self::BUSINESS)->assertStatus(422)->assertJsonPath('error.code', 'organization.slug_taken');
        $this->postJson(self::API.'/organizations', ['slug' => 'Gamma Spa!'] + self::BUSINESS)->assertJsonValidationErrors('slug');

        $this->assertSame(1, Organization::count());
        $this->assertSame($usersBefore, User::count());
    }

    public function test_the_platform_fee_is_set_per_business(): void
    {
        $t = $this->tenant('alpha');
        Sanctum::actingAs($this->operator());

        $this->patchJson(self::API."/organizations/{$t->org->id}", ['billing_plan' => 'free', 'billing_price_minor' => 0, 'platform_fee_bps' => 250])->assertOk()->assertJsonPath('organization.platform_fee_bps', 250);
        $this->patchJson(self::API."/organizations/{$t->org->id}", ['billing_plan' => 'free', 'billing_price_minor' => 0, 'platform_fee_bps' => 10001])->assertJsonValidationErrors('platform_fee_bps');
        $this->patchJson(self::API.'/organizations/999999', ['billing_plan' => 'free', 'billing_price_minor' => 0, 'platform_fee_bps' => 100])->assertNotFound();

        $this->assertSame(250, $t->org->refresh()->platform_fee_bps);
        $this->getJson(self::API)->assertOk()->assertJsonPath('organizations.0.staff', 3)->assertJsonPath('organizations.0.branches', 1);
    }

    public function test_a_bot_is_registered_without_its_secrets_ever_being_sent_back(): void
    {
        $t = $this->tenant('alpha');
        Sanctum::actingAs($this->operator());

        $created = $this->postJson(self::API.'/bots', ['organization_id' => $t->org->id] + self::BOT)->assertCreated()
            ->assertJsonPath('bot.organization', 'Alpha')
            ->assertDontSee('987654321');
        $bot = TelegramBot::where('public_id', $created->json('bot.public_id'))->sole();

        $this->assertSame(self::BOT['token'], $bot->token);
        $this->assertStringNotContainsString('987654321', DB::table('telegram_bots')->where('id', $bot->id)->value('token'));
        $this->getJson(self::API)->assertOk()->assertDontSee('987654321')->assertDontSee($bot->webhook_secret);

        // One active bot per business, so it is never ambiguous which one speaks for it.
        $this->postJson(self::API.'/bots', ['organization_id' => $t->org->id, 'username' => 'second_alpha_bot'] + self::BOT)->assertStatus(422)->assertJsonPath('error.code', 'bot.exists');
        $this->postJson(self::API.'/bots', ['token' => 'not-a-token'] + self::BOT)->assertJsonValidationErrors('token');
    }

    public function test_connecting_a_bot_gives_telegram_the_webhook_address_and_a_fresh_secret(): void
    {
        Sanctum::actingAs($this->operator());
        $bot = $this->bot();

        $this->postJson(self::API."/bots/{$bot->public_id}/connect")->assertOk()->assertJsonPath('connected', true);

        $sent = $this->telegram->webhooks[0];
        $this->assertStringEndsWith("/api/webhooks/telegram/{$bot->public_id}", $sent['url']);
        $this->assertNotSame(self::TG_SECRET, $sent['secret']);
        $this->assertSame($sent['secret'], $bot->refresh()->webhook_secret);

        // Updates signed with the secret Telegram now holds are accepted; the old secret is not.
        $this->tgText($bot, 501, '/start', $sent['secret'])->assertOk();
        $this->tgText($bot, 501, '/start', self::TG_SECRET)->assertUnauthorized();
    }

    public function test_a_switched_off_bot_stops_receiving_and_cannot_be_switched_on_over_another(): void
    {
        Sanctum::actingAs($this->operator());
        $first = $this->bot();

        $this->patchJson(self::API."/bots/{$first->public_id}", ['is_active' => false])->assertOk()->assertJsonPath('bot.is_active', false);
        $this->tgText($first, 501, '/start')->assertUnauthorized();

        $this->postJson(self::API.'/bots', self::BOT)->assertCreated(); // a replacement shared bot
        $this->patchJson(self::API."/bots/{$first->public_id}", ['is_active' => true])->assertStatus(422)->assertJsonPath('error.code', 'bot.exists');
    }
}
