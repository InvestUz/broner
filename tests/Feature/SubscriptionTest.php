<?php

namespace Tests\Feature;

use App\Domain\Booking\BookingStatus;
use App\Domain\Booking\Models\Booking;
use App\Domain\Tenancy\Models\SubscriptionPayment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;

/**
 * How the platform earns: businesses use it free or pay a monthly price,
 * as the platform operator decides, and their customers pay nothing through it.
 * The test clock is 2026-11-20 10:00 in Tashkent.
 */
class SubscriptionTest extends IntegrationTestCase
{
    private const PLATFORM = '/api/v1/platform';

    private function operator(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['is_platform_admin' => true])->save();

        return $user;
    }

    /** @return array<string, mixed> */
    private function bookingRequest(object $t, string $localTime): array
    {
        return [
            'branch_id' => $t->branch->id, 'service_id' => $t->service->id, 'employee_id' => $t->employee->id,
            'starts_at' => CarbonImmutable::parse($localTime, 'Asia/Tashkent')->utc()->toIso8601String(),
            'name' => 'Madina', 'phone' => '+998901234567',
        ];
    }

    public function test_only_the_platform_operator_decides_what_a_business_pays(): void
    {
        $t = $this->tenant('alpha');
        $url = self::PLATFORM."/organizations/{$t->org->id}";

        Sanctum::actingAs($t->owner->user); // an owner cannot make their own business free
        $this->patchJson($url, ['billing_plan' => 'free', 'billing_price_minor' => 0])->assertNotFound();
        $this->postJson("$url/subscription-payments", ['amount_minor' => 1, 'months' => 12, 'method' => 'cash'])->assertNotFound();

        Sanctum::actingAs($this->operator());
        $this->patchJson($url, ['billing_plan' => 'paid', 'billing_price_minor' => 0])->assertStatus(422)->assertJsonPath('error.code', 'subscription.price_required');
        $this->patchJson($url, ['billing_plan' => 'gold', 'billing_price_minor' => 1])->assertJsonValidationErrors('billing_plan');

        $this->patchJson($url, ['billing_plan' => 'paid', 'billing_price_minor' => 30_000_000])->assertOk()
            ->assertJsonPath('organization.subscription.plan', 'paid')
            ->assertJsonPath('organization.subscription.monthly_price_minor', 30_000_000)
            ->assertJsonPath('organization.subscription.paid_until', '2026-11-20') // covered today; the grace period is the time to pay
            ->assertJsonPath('organization.subscription.status', 'active');
    }

    public function test_each_recorded_payment_extends_the_paid_period_from_where_it_ends(): void
    {
        $t = $this->tenant('alpha');
        $operator = $this->operator();
        Sanctum::actingAs($operator);
        $url = self::PLATFORM."/organizations/{$t->org->id}";

        // A business on the free plan owes nothing, so there is nothing to record.
        $this->postJson("$url/subscription-payments", ['amount_minor' => 30_000_000, 'months' => 1, 'method' => 'cash'])
            ->assertStatus(422)->assertJsonPath('error.code', 'subscription.not_paid_plan');

        $this->patchJson($url, ['billing_plan' => 'paid', 'billing_price_minor' => 30_000_000])->assertOk();
        $this->postJson("$url/subscription-payments", ['amount_minor' => 30_000_000, 'months' => 1, 'method' => 'bank_transfer', 'note' => 'Invoice 14'])
            ->assertCreated()
            ->assertJsonPath('payment.period_from', '2026-11-21')
            ->assertJsonPath('payment.period_to', '2026-12-20')
            ->assertJsonPath('organization.subscription.paid_until', '2026-12-20');
        $this->postJson("$url/subscription-payments", ['amount_minor' => 60_000_000, 'months' => 2, 'method' => 'cash'])
            ->assertCreated()->assertJsonPath('payment.period_from', '2026-12-21')->assertJsonPath('payment.period_to', '2027-02-20');

        $this->postJson("$url/subscription-payments", ['amount_minor' => 0, 'months' => 40, 'method' => 'barter'])
            ->assertJsonValidationErrors(['amount_minor', 'months', 'method']);

        $this->assertSame(90_000_000, (int) SubscriptionPayment::where('organization_id', $t->org->id)->sum('amount_minor'));
        $this->assertSame($operator->id, SubscriptionPayment::first()->recorded_by_user_id);

        // The owner sees what was paid and until when.
        Sanctum::actingAs($t->owner->user);
        $this->getJson('/api/v1/organizations/alpha/admin')->assertOk()
            ->assertJsonPath('subscription.paid_until', '2027-02-20')
            ->assertJsonPath('subscription.status', 'active')
            ->assertJsonCount(2, 'subscription.payments');
    }

    public function test_an_unpaid_business_stops_taking_bookings_after_the_grace_period_and_resumes_when_paid(): void
    {
        $t = $this->tenant('alpha');
        Sanctum::actingAs($this->operator());
        $url = self::PLATFORM."/organizations/{$t->org->id}";
        $this->patchJson($url, ['billing_plan' => 'paid', 'billing_price_minor' => 30_000_000])->assertOk(); // paid until 20 November

        $this->travelTo('2026-11-23 05:00:00'); // third day after: still inside the grace period
        $this->getJson(self::PLATFORM)->assertJsonPath('organizations.0.subscription.status', 'grace');
        $this->getJson('/api/v1/public/alpha/catalog')->assertJsonPath('accepting_bookings', true);
        $this->postJson('/api/v1/public/alpha/bookings', $this->bookingRequest($t, '2026-11-24 11:00'))->assertCreated();

        $this->travelTo('2026-11-24 05:00:00');
        $this->getJson(self::PLATFORM)->assertJsonPath('organizations.0.subscription.status', 'suspended');
        $this->getJson('/api/v1/public/alpha/catalog')->assertOk()->assertJsonPath('accepting_bookings', false);
        $this->postJson('/api/v1/public/alpha/bookings', $this->bookingRequest($t, '2026-11-25 11:00'))
            ->assertForbidden()->assertJsonPath('error.code', 'organization.suspended');
        $this->assertSame(1, Booking::count());

        // Staff are not locked out: they still see their day and can find out why bookings stopped.
        Sanctum::actingAs($t->employee->user);
        $this->getJson('/api/v1/organizations/alpha/appointments')->assertOk();
        $this->actingAs($t->owner->user)->withoutVite()->get('/staff/alpha')
            ->assertOk()->assertViewHas('workspace', fn (array $w) => $w['subscription']['status'] === 'suspended');

        Sanctum::actingAs($this->operator());
        $this->postJson("$url/subscription-payments", ['amount_minor' => 30_000_000, 'months' => 1, 'method' => 'cash'])
            ->assertCreated()->assertJsonPath('payment.period_from', '2026-11-24'); // a lapsed business pays from today, not for the gap
        $this->postJson('/api/v1/public/alpha/bookings', $this->bookingRequest($t, '2026-11-25 11:00'))->assertCreated();
    }

    public function test_a_free_business_is_never_suspended(): void
    {
        $t = $this->tenant('alpha');

        $this->travel(2)->years();

        $this->getJson('/api/v1/public/alpha/catalog')->assertOk()->assertJsonPath('accepting_bookings', true);
        Sanctum::actingAs($t->owner->user);
        $this->getJson('/api/v1/organizations/alpha/admin')->assertJsonPath('subscription.status', 'free')->assertJsonPath('subscription.paid_until', null);
    }

    public function test_customers_are_never_asked_for_money_when_customer_payments_are_off(): void
    {
        config(['payments.customer_payments' => false]);
        $t = $this->tenant('alpha'); // its service has a 50 000 deposit configured
        $this->fakeAccount($t);

        $this->getJson('/api/v1/public/alpha/catalog')->assertOk()
            ->assertJsonPath('online_payments', false)
            ->assertJsonPath('services.0.deposit_minor', 0);

        $reference = $this->postJson('/api/v1/public/alpha/bookings', $this->bookingRequest($t, '2026-11-21 11:00'))->assertCreated()
            ->assertJsonPath('booking.status', 'confirmed') // no prepayment to wait for
            ->assertJsonPath('booking.deposit_minor', 0)
            ->assertJsonPath('booking.pay_by', null)
            ->assertJsonPath('booking.online_payments', false)
            ->json('booking.reference');

        $this->postJson("/api/v1/public/bookings/$reference/payments", ['purpose' => 'full'])
            ->assertNotFound()->assertJsonPath('error.code', 'payment.disabled');
        $this->assertSame(0, $this->fakeGateway->createCalls);
        $this->assertSame(BookingStatus::Confirmed, Booking::where('reference', $reference)->sole()->status);
    }

    public function test_the_bot_offers_no_pay_buttons_when_customer_payments_are_off(): void
    {
        config(['payments.customer_payments' => false]);
        $t = $this->tenant('alpha');
        $this->fakeAccount($t);
        $bot = $this->bot($t);
        $this->tgText($bot, 501, '/start');
        $this->tgTap($bot, 501, 'book');
        $this->tgTap($bot, 501, "svc:{$t->service->id}");
        $this->tgTap($bot, 501, "br:{$t->branch->id}");
        $this->tgTap($bot, 501, "emp:{$t->employee->id}");
        $this->tgTap($bot, 501, 'day:2026-11-21');
        $this->tgTap($bot, 501, 'slot:1100');

        $booking = Booking::sole();
        $this->assertSame(BookingStatus::Confirmed, $booking->status);
        $callbacks = collect($this->telegram->sent)->flatMap(fn (array $m) => collect($m['keyboard'])->flatten(1)->pluck('callback_data'))->filter();
        $this->assertFalse($callbacks->contains(fn (string $data) => str_starts_with($data, 'pay:')));
    }
}
