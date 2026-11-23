<?php

namespace Tests\Feature;

use App\Domain\Booking\Models\Service;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Notifications\Models\NotificationSetting;
use App\Domain\Payments\Models\PaymentProviderAccount;
use App\Domain\Telegram\Models\TelegramStaffLink;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

/** Organization administration through the API, and staff changing their own password. */
class AdministrationTest extends IntegrationTestCase
{
    private const ADMIN = '/api/v1/organizations/alpha/admin';

    private const BRANCH = ['name' => 'Riverside', 'address' => 'Navoi 5', 'opens_at' => '10:00', 'closes_at' => '19:00', 'is_active' => true];

    private const SERVICE = ['name' => 'Shave', 'duration_minutes' => 30, 'price_minor' => 6_000_000, 'deposit_minor' => 0, 'is_active' => true];

    private const ACCOUNT = ['branch_id' => null, 'mode' => 'live', 'api_key' => 'tz_live_key_123', 'webhook_secret' => 'whsec_first_1', 'cash_desk_code' => null, 'sign_requests' => false];

    public function test_administration_is_for_owners_of_that_business_only(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');

        $this->getJson(self::ADMIN)->assertUnauthorized();

        Sanctum::actingAs($alpha->manager->user);
        $this->getJson(self::ADMIN)->assertForbidden();
        $this->postJson(self::ADMIN.'/branches', self::BRANCH)->assertForbidden();

        Sanctum::actingAs($beta->owner->user);
        $this->getJson(self::ADMIN)->assertForbidden();
        $this->patchJson(self::ADMIN.'/organization', ['name' => 'Taken over', 'timezone' => 'UTC', 'default_locale' => 'en', 'require_booking_approval' => false])->assertForbidden();

        $this->assertSame('Alpha', $alpha->org->refresh()->name);
        $this->assertSame(1, Branch::where('organization_id', $alpha->org->id)->count());
    }

    public function test_an_owner_cannot_reach_another_business_records_through_their_own_admin(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');
        $betaAccount = $this->tezcheckAccount($beta);
        Sanctum::actingAs($alpha->owner->user);

        $this->patchJson(self::ADMIN."/branches/{$beta->branch->id}", self::BRANCH)->assertNotFound();
        $this->patchJson(self::ADMIN."/services/{$beta->service->id}", self::SERVICE)->assertNotFound();
        $this->patchJson(self::ADMIN."/staff/{$beta->employee->id}", ['role' => 'employee', 'branch_id' => null, 'commission_bps' => 0, 'is_active' => false])->assertNotFound();
        $this->patchJson(self::ADMIN."/payment-accounts/{$betaAccount->public_id}", ['is_active' => false])->assertNotFound();
        // A place of another business cannot be given to one's own staff either.
        $this->patchJson(self::ADMIN."/staff/{$alpha->employee->id}", ['role' => 'employee', 'branch_id' => $beta->branch->id, 'commission_bps' => 0, 'is_active' => true])->assertNotFound();

        $this->assertTrue($beta->employee->refresh()->is_active);
        $this->assertTrue($betaAccount->refresh()->is_active);
        $this->assertSame('beta central', $beta->branch->refresh()->name);
    }

    public function test_an_owner_edits_the_business_places_and_services(): void
    {
        $t = $this->tenant('alpha');
        Sanctum::actingAs($t->owner->user);

        $this->patchJson(self::ADMIN.'/organization', ['name' => 'Alpha Studio', 'timezone' => 'Asia/Samarkand', 'default_locale' => 'ru', 'require_booking_approval' => true])
            ->assertOk()->assertJsonPath('organization.name', 'Alpha Studio');
        $this->assertTrue($t->org->refresh()->require_booking_approval);
        $this->assertSame('alpha', $t->org->slug); // the address of the booking page does not move

        $branchId = $this->postJson(self::ADMIN.'/branches', self::BRANCH)->assertCreated()->json('branch.id');
        $this->patchJson(self::ADMIN."/branches/$branchId", ['is_active' => false] + self::BRANCH)->assertOk();
        $serviceId = $this->postJson(self::ADMIN.'/services', self::SERVICE)->assertCreated()->json('service.id');
        $this->patchJson(self::ADMIN."/services/$serviceId", ['price_minor' => 7_000_000] + self::SERVICE)->assertOk();

        $this->assertSame(7_000_000, Service::find($serviceId)->price_minor);
        // A closed place disappears from the public booking page; the new service appears.
        $this->getJson('/api/v1/public/alpha/catalog')->assertOk()
            ->assertJsonMissing(['name' => 'Riverside'])
            ->assertJsonFragment(['name' => 'Shave', 'price_minor' => 7_000_000]);
    }

    public function test_invalid_places_and_services_are_refused(): void
    {
        $t = $this->tenant('alpha');
        Sanctum::actingAs($t->owner->user);

        $this->postJson(self::ADMIN.'/branches', ['closes_at' => '09:00'] + self::BRANCH)->assertJsonValidationErrors('closes_at');
        $this->postJson(self::ADMIN.'/services', ['deposit_minor' => 9_000_000] + self::SERVICE)->assertJsonValidationErrors('deposit_minor');
        $this->postJson(self::ADMIN.'/services', ['price_minor' => 59.5] + self::SERVICE)->assertJsonValidationErrors('price_minor');
        $this->patchJson(self::ADMIN.'/organization', ['name' => 'A', 'timezone' => 'Mars/Olympus', 'default_locale' => 'en', 'require_booking_approval' => false])->assertJsonValidationErrors('timezone');
    }

    public function test_adding_a_person_creates_an_account_with_a_one_time_temporary_password(): void
    {
        $t = $this->tenant('alpha');
        Sanctum::actingAs($t->owner->user);
        $person = ['name' => 'Nodira', 'email' => 'Nodira@Example.test', 'role' => 'employee', 'branch_id' => $t->branch->id, 'commission_bps' => 1500];

        $response = $this->postJson(self::ADMIN.'/staff', $person)->assertCreated()->assertJsonPath('staff.email', 'nodira@example.test');
        $password = $response->json('temporary_password');

        $user = User::where('email', 'nodira@example.test')->sole();
        $this->assertTrue(Hash::check($password, $user->password));
        $this->assertSame(1500, Membership::where('user_id', $user->id)->sole()->commission_bps);
        $this->getJson(self::ADMIN)->assertOk()->assertDontSee($password);

        $this->postJson(self::ADMIN.'/staff', $person)->assertStatus(422)->assertJsonPath('error.code', 'staff.already_member');
        $this->postJson(self::ADMIN.'/staff', ['email' => 'other@example.test', 'branch_id' => null] + $person)->assertStatus(422)->assertJsonPath('error.code', 'staff.branch_required');
    }

    public function test_adding_someone_who_already_has_an_account_leaves_their_password_alone(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');
        $existing = $beta->manager->user;
        $passwordBefore = $existing->password;
        Sanctum::actingAs($alpha->owner->user);

        $this->postJson(self::ADMIN.'/staff', ['name' => 'Ignored', 'email' => $existing->email, 'role' => 'manager', 'branch_id' => null, 'commission_bps' => 0])
            ->assertCreated()->assertJsonPath('temporary_password', null);

        $this->assertSame($passwordBefore, $existing->refresh()->password);
        $this->assertSame(2, Membership::where('user_id', $existing->id)->count());
    }

    public function test_the_last_owner_cannot_be_removed_or_demoted(): void
    {
        $t = $this->tenant('alpha');
        Sanctum::actingAs($t->owner->user);
        $ownerUrl = self::ADMIN."/staff/{$t->owner->id}";

        $this->patchJson($ownerUrl, ['role' => 'manager', 'branch_id' => null, 'commission_bps' => 0, 'is_active' => true])->assertStatus(422)->assertJsonPath('error.code', 'staff.last_owner');
        $this->patchJson($ownerUrl, ['role' => 'owner', 'branch_id' => null, 'commission_bps' => 0, 'is_active' => false])->assertStatus(422)->assertJsonPath('error.code', 'staff.last_owner');
        $this->assertSame(Role::Owner, $t->owner->refresh()->role);

        // With a second owner in place, the first may step down.
        $this->patchJson(self::ADMIN."/staff/{$t->manager->id}", ['role' => 'owner', 'branch_id' => null, 'commission_bps' => 0, 'is_active' => true])->assertOk();
        $this->patchJson($ownerUrl, ['role' => 'manager', 'branch_id' => null, 'commission_bps' => 0, 'is_active' => true])->assertOk();
        $this->assertSame(Role::Manager, $t->owner->refresh()->role);
    }

    public function test_someone_removed_from_the_staff_loses_the_workspace_and_the_bot(): void
    {
        $t = $this->tenant('alpha');
        $bot = $this->bot($t);
        $this->linkStaff($bot, $t->employee, 777);
        Sanctum::actingAs($t->owner->user);

        $this->patchJson(self::ADMIN."/staff/{$t->employee->id}", ['role' => 'employee', 'branch_id' => $t->branch->id, 'commission_bps' => 1000, 'is_active' => false])
            ->assertOk()->assertJsonPath('staff.is_active', false);

        $this->assertSame(0, TelegramStaffLink::where('membership_id', $t->employee->id)->whereNull('revoked_at')->count());
        Sanctum::actingAs($t->employee->user);
        $this->getJson('/api/v1/organizations/alpha/tasks')->assertForbidden();
    }

    public function test_payment_secrets_are_stored_encrypted_and_never_sent_back(): void
    {
        $t = $this->tenant('alpha');
        Sanctum::actingAs($t->owner->user);

        $created = $this->postJson(self::ADMIN.'/payment-accounts', self::ACCOUNT)->assertCreated()
            ->assertJsonPath('payment_account.provider', 'tezcheck')
            ->assertDontSee('tz_live_key_123')->assertDontSee('whsec_first_1');
        $account = PaymentProviderAccount::where('public_id', $created->json('payment_account.public_id'))->sole();

        $this->assertStringEndsWith("/api/webhooks/payments/tezcheck/{$account->public_id}", $created->json('payment_account.webhook_url'));
        $this->assertSame('tz_live_key_123', $account->credential('api_key'));
        $this->assertStringNotContainsString('tz_live_key_123', DB::table('payment_provider_accounts')->where('id', $account->id)->value('credentials'));
        $this->getJson(self::ADMIN)->assertOk()->assertDontSee('tz_live_key_123')->assertDontSee('whsec_first_1');

        // A second active account for the same scope would make it ambiguous which one takes a payment.
        $this->postJson(self::ADMIN.'/payment-accounts', self::ACCOUNT)->assertStatus(422)->assertJsonPath('error.code', 'payment_account.exists');
    }

    public function test_rotating_a_webhook_secret_keeps_the_previous_one_valid_and_an_account_can_be_switched_off(): void
    {
        $t = $this->tenant('alpha');
        Sanctum::actingAs($t->owner->user);
        $publicId = $this->postJson(self::ADMIN.'/payment-accounts', self::ACCOUNT)->json('payment_account.public_id');
        $url = self::ADMIN."/payment-accounts/$publicId";

        $this->patchJson($url, ['is_active' => true, 'webhook_secret' => 'whsec_second_2'])->assertOk()->assertDontSee('whsec_second_2');
        $account = PaymentProviderAccount::where('public_id', $publicId)->sole();
        $this->assertSame(['whsec_second_2', 'whsec_first_1'], $account->credentials['webhook_secrets']);
        $this->assertSame('tz_live_key_123', $account->credential('api_key')); // an empty key field keeps the current key

        $this->patchJson($url, ['is_active' => false])->assertOk()->assertJsonPath('payment_account.is_active', false);
        $this->assertNull(PaymentProviderAccount::resolveFor($t->org->id, $t->branch->id));
    }

    public function test_switching_a_notification_off_stops_it_being_sent(): void
    {
        $t = $this->tenant('alpha');
        Sanctum::actingAs($t->owner->user);

        $this->getJson(self::ADMIN)->assertOk()
            ->assertJsonFragment(['event' => 'booking_created', 'channels' => ['telegram' => true, 'email' => true, 'sms' => false, 'web' => true]]);

        $this->putJson(self::ADMIN.'/notifications', ['event' => 'booking_created', 'channel' => 'email', 'enabled' => false])->assertOk();
        $this->putJson(self::ADMIN.'/notifications', ['event' => 'no_such_event', 'channel' => 'email', 'enabled' => false])->assertJsonValidationErrors('event');

        $this->assertFalse(NotificationSetting::where('organization_id', $t->org->id)->where('event', 'booking_created')->where('channel', 'email')->sole()->enabled);
        $this->booking($t);
        $this->assertSame(0, NotificationDelivery::where('event', 'booking_created')->where('channel', 'email')->count());
    }

    public function test_staff_change_their_own_password(): void
    {
        $t = $this->tenant('alpha');
        $user = $t->employee->user;
        $this->withoutVite();

        $this->put('/staff/password', ['current_password' => 'x', 'password' => 'a-new-long-password', 'password_confirmation' => 'a-new-long-password'])
            ->assertRedirect('/staff/login');

        $this->actingAs($user);
        $this->put('/staff/password', ['current_password' => 'wrong', 'password' => 'a-new-long-password', 'password_confirmation' => 'a-new-long-password'])
            ->assertSessionHasErrors('current_password');
        $this->put('/staff/password', ['current_password' => 'password', 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check('password', $user->refresh()->password));

        $this->put('/staff/password', ['current_password' => 'password', 'password' => 'a-new-long-password', 'password_confirmation' => 'a-new-long-password'])
            ->assertRedirect('/staff/password')->assertSessionHas('status');
        $this->assertTrue(Hash::check('a-new-long-password', $user->refresh()->password));
    }
}
