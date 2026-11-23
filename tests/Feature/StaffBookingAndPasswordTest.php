<?php

namespace Tests\Feature;

use App\Domain\Booking\BookingStatus;
use App\Domain\Booking\Models\Booking;
use App\Domain\Shared\Channel;
use App\Domain\Tenancy\Models\Customer;
use App\Domain\Tenancy\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

/**
 * Bookings made and changed by staff, customers moving their own booking, and
 * getting back into an account after a forgotten password.
 * The test clock is 2026-11-20 10:00 in Tashkent.
 */
class StaffBookingAndPasswordTest extends IntegrationTestCase
{
    private const API = '/api/v1/organizations/alpha';

    private function at(string $localTime): string
    {
        return CarbonImmutable::parse($localTime, 'Asia/Tashkent')->utc()->toIso8601String();
    }

    /** @return array<string, mixed> */
    private function walkIn(object $t, string $localTime, array $extra = []): array
    {
        return $extra + [
            'branch_id' => $t->branch->id, 'service_id' => $t->service->id, 'employee_id' => $t->employee->id,
            'starts_at' => $this->at($localTime), 'name' => 'Phone caller', 'phone' => '+998905556677',
        ];
    }

    public function test_staff_book_for_a_customer_who_phoned_and_the_booking_is_confirmed_at_once(): void
    {
        config(['payments.customer_payments' => false]);
        $t = $this->tenant('alpha');
        Sanctum::actingAs($t->employee->user);

        $this->postJson(self::API.'/bookings', $this->walkIn($t, '2026-11-21 11:00'))->assertCreated()
            ->assertJsonPath('booking.status', 'confirmed')
            ->assertJsonPath('booking.channel', 'physical_pos')
            ->assertJsonPath('booking.customer.phone', '+998905556677');

        // The same rules as everywhere else: a taken or unoffered time is refused.
        $this->postJson(self::API.'/bookings', $this->walkIn($t, '2026-11-21 11:00'))->assertStatus(422)->assertJsonPath('error.code', 'booking.slot_taken');
        $this->postJson(self::API.'/bookings', $this->walkIn($t, '2026-11-21 03:00'))->assertStatus(422)->assertJsonPath('error.code', 'booking.outside_hours');
        $this->postJson(self::API.'/bookings', $this->walkIn($t, '2026-11-21 12:00', ['phone' => 'call me']))->assertJsonValidationErrors('phone');
    }

    public function test_an_employee_books_only_for_themselves_and_a_manager_for_their_branch(): void
    {
        $t = $this->tenant('alpha');
        $colleague = $this->staff($t->org, Role::Employee, $t->branch);
        $beta = $this->tenant('beta');

        Sanctum::actingAs($t->employee->user);
        $this->postJson(self::API.'/bookings', $this->walkIn($t, '2026-11-21 11:00', ['employee_id' => $colleague->id]))
            ->assertForbidden()->assertJsonPath('error.code', 'booking.forbidden');

        Sanctum::actingAs($t->manager->user);
        $this->postJson(self::API.'/bookings', $this->walkIn($t, '2026-11-21 11:00', ['employee_id' => $colleague->id]))->assertCreated();

        Sanctum::actingAs($beta->owner->user);
        $this->postJson(self::API.'/bookings', $this->walkIn($t, '2026-11-21 13:00'))->assertForbidden();
        $this->assertSame(1, Booking::count());
    }

    public function test_a_managers_own_booking_skips_the_approval_queue(): void
    {
        config(['payments.customer_payments' => false]);
        $t = $this->tenant('alpha', ['require_booking_approval' => true]);

        Sanctum::actingAs($t->manager->user);
        $this->postJson(self::API.'/bookings', $this->walkIn($t, '2026-11-21 11:00'))->assertCreated()->assertJsonPath('booking.status', 'confirmed');

        Sanctum::actingAs($t->employee->user);
        $this->postJson(self::API.'/bookings', $this->walkIn($t, '2026-11-21 13:00'))->assertCreated()->assertJsonPath('booking.status', 'pending');
    }

    public function test_staff_cancel_and_move_bookings_within_what_they_handle(): void
    {
        $t = $this->tenant('alpha');
        $colleague = $this->staff($t->org, Role::Employee, $t->branch);
        $mine = $this->booking($t, hoursFromNow: 26); // 2026-11-21 11:00
        $theirs = $this->booking($t, hoursFromNow: 28, employee: $colleague);

        Sanctum::actingAs($t->employee->user);
        $this->postJson(self::API."/bookings/{$theirs->reference}/cancel")->assertForbidden();
        $this->postJson(self::API."/bookings/{$mine->reference}/reschedule", ['starts_at' => $this->at('2026-11-21 15:00')])->assertOk()
            ->assertJsonPath('booking.starts_at', $this->at('2026-11-21 15:00'));
        $this->postJson(self::API."/bookings/{$mine->reference}/reschedule", ['starts_at' => $this->at('2026-11-21 15:07')])
            ->assertStatus(422)->assertJsonPath('error.code', 'booking.outside_hours');
        $this->postJson(self::API."/bookings/{$mine->reference}/cancel")->assertOk()->assertJsonPath('booking.status', 'cancelled');

        Sanctum::actingAs($t->manager->user);
        $this->postJson(self::API."/bookings/{$theirs->reference}/cancel")->assertOk();
        $this->assertSame(BookingStatus::Cancelled, $theirs->refresh()->status);
    }

    public function test_a_booking_of_another_business_cannot_be_cancelled_or_moved(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');
        $theirs = $this->booking($beta);
        $statusBefore = $theirs->status;
        $startsBefore = $theirs->starts_at->toIso8601String();

        Sanctum::actingAs($alpha->owner->user);
        $this->postJson(self::API."/bookings/{$theirs->reference}/cancel")->assertNotFound();
        $this->postJson(self::API."/bookings/{$theirs->reference}/reschedule", ['starts_at' => $this->at('2026-11-21 15:00')])->assertNotFound();
        $this->assertSame($statusBefore, $theirs->refresh()->status);
        $this->assertSame($startsBefore, $theirs->starts_at->toIso8601String());
    }

    public function test_a_customer_moves_their_own_booking_to_another_offered_time(): void
    {
        $t = $this->tenant('alpha');
        $booking = $this->booking($t, hoursFromNow: 26);
        $other = $this->booking($t, hoursFromNow: 30); // 15:00 is taken
        $url = "/api/v1/public/bookings/{$booking->reference}/reschedule";

        $this->getJson("/api/v1/public/bookings/{$booking->reference}")->assertJsonPath('booking.slot_query.employee_id', $t->employee->id);
        $this->postJson($url, ['starts_at' => $other->starts_at->toIso8601String()])->assertStatus(422)->assertJsonPath('error.code', 'booking.slot_taken');
        $this->postJson($url, ['starts_at' => $this->at('2026-11-22 12:00')])->assertOk()->assertJsonPath('booking.starts_at', $this->at('2026-11-22 12:00'));
        $this->assertNull($booking->refresh()->reminder_sent_at); // a new time gets a new reminder

        $this->travelTo('2026-11-22 08:00:00'); // the visit has started
        $this->postJson($url, ['starts_at' => $this->at('2026-11-23 12:00')])->assertStatus(422)->assertJsonPath('error.code', 'booking.not_reschedulable');
    }

    public function test_an_owner_gives_staff_who_forgot_their_password_a_new_one(): void
    {
        $t = $this->tenant('alpha');
        $user = $t->employee->user;
        $user->createToken('phone');
        $url = '/api/v1/organizations/alpha/admin/staff/'.$t->employee->id.'/password';

        Sanctum::actingAs($t->manager->user);
        $this->postJson($url)->assertForbidden(); // owners only

        Sanctum::actingAs($t->owner->user);
        $password = $this->postJson($url)->assertOk()->json('temporary_password');

        $this->assertTrue(Hash::check($password, $user->refresh()->password));
        $this->assertSame(0, $user->tokens()->count()); // signed out of everything
        $this->assertFalse(Hash::check('password', $user->password));
    }

    public function test_an_owner_cannot_reset_an_account_another_business_also_uses(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');
        $shared = $beta->manager->user;
        Sanctum::actingAs($alpha->owner->user);
        $id = $this->postJson('/api/v1/organizations/alpha/admin/staff', ['name' => 'x', 'email' => $shared->email, 'role' => 'manager', 'branch_id' => null, 'commission_bps' => 0])->json('staff.id');

        $this->postJson("/api/v1/organizations/alpha/admin/staff/$id/password")
            ->assertStatus(422)->assertJsonPath('error.code', 'staff.password_not_resettable');
        $this->postJson('/api/v1/organizations/alpha/admin/staff/'.$beta->employee->id.'/password')->assertNotFound(); // not alpha's
        $this->assertTrue(Hash::check('password', $shared->refresh()->password));
    }

    public function test_the_platform_operator_gives_an_owner_who_forgot_their_password_a_new_one(): void
    {
        $t = $this->tenant('alpha');
        $operator = User::factory()->create();
        $operator->forceFill(['is_platform_admin' => true])->save();
        $url = "/api/v1/platform/organizations/{$t->org->id}/owner-password";

        Sanctum::actingAs($t->owner->user);
        $this->postJson($url, ['email' => $t->owner->user->email])->assertNotFound();

        Sanctum::actingAs($operator);
        $this->postJson($url, ['email' => $t->employee->user->email])->assertNotFound(); // only owners are reset here
        $password = $this->postJson($url, ['email' => strtoupper($t->owner->user->email)])->assertOk()->json('temporary_password');

        $this->assertTrue(Hash::check($password, $t->owner->user->refresh()->password));
    }

    public function test_a_walk_in_customer_is_found_again_by_phone(): void
    {
        $t = $this->tenant('alpha');
        Sanctum::actingAs($t->employee->user);

        $this->postJson(self::API.'/bookings', $this->walkIn($t, '2026-11-21 11:00'))->assertCreated();
        $this->postJson(self::API.'/bookings', $this->walkIn($t, '2026-11-21 13:00', ['name' => 'Different spelling']))->assertCreated();

        $this->assertSame(1, Customer::where('phone', '+998905556677')->count());
        $this->assertSame(2, Booking::where('channel', Channel::PhysicalPos)->count());
    }
}
