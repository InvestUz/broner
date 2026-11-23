<?php

namespace Tests\Feature;

use App\Domain\Booking\BookingService;
use App\Domain\Booking\BookingStatus;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Payments\Models\Commission;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentPurpose;
use App\Domain\Payments\PaymentService;
use App\Domain\Payments\PaymentState;
use App\Domain\Shared\Channel;
use App\Domain\Tenancy\Models\Customer;
use App\Domain\Workforce\AttendanceService;
use App\Domain\Workforce\Models\AttendanceRecord;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;

/**
 * Rules found missing by the business-process audit: bookable times, unpaid
 * holds, money left on cancelled bookings, reaching web customers, and
 * forgotten check-outs. The test clock is 2026-11-20 10:00 in Tashkent.
 */
class ProcessGapsTest extends IntegrationTestCase
{
    private const PUBLIC = '/api/v1/public/alpha';

    /** @return array<string, mixed> */
    private function request(object $t, string $localTime, array $extra = []): array
    {
        return $extra + [
            'branch_id' => $t->branch->id, 'service_id' => $t->service->id, 'employee_id' => $t->employee->id,
            'starts_at' => CarbonImmutable::parse($localTime, 'Asia/Tashkent')->utc()->toIso8601String(),
            'name' => 'Madina', 'phone' => '+998901234567',
        ];
    }

    public function test_only_times_the_business_offers_can_be_booked(): void
    {
        $t = $this->tenant('alpha');

        $this->postJson(self::PUBLIC.'/bookings', $this->request($t, '2026-11-21 03:00'))->assertStatus(422)->assertJsonPath('error.code', 'booking.outside_hours');
        $this->postJson(self::PUBLIC.'/bookings', $this->request($t, '2026-11-21 17:30'))->assertStatus(422)->assertJsonPath('error.code', 'booking.outside_hours'); // would end after closing
        $this->postJson(self::PUBLIC.'/bookings', $this->request($t, '2026-11-21 11:07'))->assertStatus(422)->assertJsonPath('error.code', 'booking.outside_hours');
        $this->postJson(self::PUBLIC.'/bookings', $this->request($t, '2027-06-01 11:00'))->assertStatus(422)->assertJsonPath('error.code', 'booking.too_far_ahead');
        // A manager is staff, but not someone customers book.
        $this->postJson(self::PUBLIC.'/bookings', $this->request($t, '2026-11-21 11:00', ['employee_id' => $t->manager->id]))->assertStatus(422)->assertJsonPath('error.code', 'booking.invalid_selection');

        $this->postJson(self::PUBLIC.'/bookings', $this->request($t, '2026-11-21 11:00'))->assertCreated();
    }

    public function test_a_planned_shift_limits_the_times_offered_that_day(): void
    {
        $t = $this->tenant('alpha');
        app(AttendanceService::class)->scheduleShift($t->owner, $t->employee, $t->branch->id,
            CarbonImmutable::parse('2026-11-21 13:00', 'Asia/Tashkent')->utc(), CarbonImmutable::parse('2026-11-21 18:00', 'Asia/Tashkent')->utc());
        $query = ['branch_id' => $t->branch->id, 'service_id' => $t->service->id, 'employee_id' => $t->employee->id];

        $this->getJson(self::PUBLIC.'/slots?'.http_build_query($query + ['date' => '2026-11-21']))->assertOk()
            ->assertJsonCount(5, 'slots')
            ->assertJsonPath('slots.0', CarbonImmutable::parse('2026-11-21 13:00', 'Asia/Tashkent')->utc()->toIso8601String());
        $this->postJson(self::PUBLIC.'/bookings', $this->request($t, '2026-11-21 11:00'))->assertStatus(422)->assertJsonPath('error.code', 'booking.outside_hours');

        // A day with no shifts planned still follows the branch's opening hours.
        $this->getJson(self::PUBLIC.'/slots?'.http_build_query($query + ['date' => '2026-11-22']))->assertOk()->assertJsonCount(9, 'slots');
    }

    public function test_a_booking_that_never_gets_its_deposit_gives_the_time_back(): void
    {
        $t = $this->tenant('alpha');
        $this->fakeAccount($t);
        $booking = $this->booking($t);
        $payment = app(PaymentService::class)->initiateForBooking($booking, PaymentPurpose::Deposit, Channel::Web);
        $slot = ['branch_id' => $t->branch->id, 'service_id' => $t->service->id, 'employee_id' => $t->employee->id, 'date' => '2026-11-21'];
        $this->getJson("/api/v1/public/bookings/{$booking->reference}")->assertOk()->assertJsonPath('booking.pay_by', '2026-11-20T05:30:00+00:00');

        $this->travel(29)->minutes();
        $this->artisan('bookings:release-unpaid')->assertSuccessful();
        $this->assertSame(BookingStatus::Pending, $booking->refresh()->status);
        $this->getJson(self::PUBLIC.'/slots?'.http_build_query($slot))->assertJsonCount(8, 'slots');

        $this->travel(2)->minutes();
        $this->artisan('bookings:release-unpaid')->assertSuccessful();

        $this->assertSame(BookingStatus::Cancelled, $booking->refresh()->status);
        $this->assertSame(PaymentState::Canceled, $payment->refresh()->state); // the checkout link no longer takes money
        $this->getJson(self::PUBLIC.'/slots?'.http_build_query($slot))->assertJsonCount(9, 'slots');
    }

    public function test_a_customer_who_paid_just_in_time_keeps_the_booking(): void
    {
        $t = $this->tenant('alpha');
        $this->fakeAccount($t);
        $booking = $this->booking($t);
        $payment = app(PaymentService::class)->initiateForBooking($booking, PaymentPurpose::Deposit, Channel::Web);
        // The provider has the money, but its webhook has not reached us yet.
        $this->fakeGateway->setState($payment->provider_bill_id, PaymentState::Succeeded, feeMinor: 0);

        $this->travel(45)->minutes();
        $this->artisan('bookings:release-unpaid')->assertSuccessful();

        $this->assertSame(BookingStatus::Confirmed, $booking->refresh()->status);
        $this->assertSame(PaymentState::Succeeded, $payment->refresh()->state);
    }

    public function test_a_booking_still_awaiting_approval_is_released_only_when_its_time_comes(): void
    {
        $t = $this->tenant('alpha', ['require_booking_approval' => true]);
        $t->service->update(['deposit_minor' => 0]);
        $booking = $this->booking($t);

        $this->travel(5)->hours();
        $this->artisan('bookings:release-unpaid');
        $this->assertSame(BookingStatus::Pending, $booking->refresh()->status);

        $this->travel(20)->hours();
        $this->artisan('bookings:release-unpaid');
        $this->assertSame(BookingStatus::Cancelled, $booking->refresh()->status);
    }

    public function test_money_held_for_a_cancelled_booking_is_listed_and_returned_with_its_commission(): void
    {
        $t = $this->tenant('alpha');
        $booking = $this->booking($t);
        app(PaymentService::class)->recordOffline($booking, 15_000_000, PaymentMethod::Cash, $t->manager->user);
        $this->assertSame(1_500_000, Commission::where('booking_id', $booking->id)->sole()->amount_minor);
        $this->postJson("/api/v1/public/bookings/{$booking->reference}/cancel")->assertOk();
        $url = '/api/v1/organizations/alpha/refunds-due';

        Sanctum::actingAs($t->employee->user);
        $this->getJson($url)->assertForbidden();

        Sanctum::actingAs($t->manager->user);
        $paymentReference = $this->getJson($url)->assertOk()->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.refundable_minor', 15_000_000)
            ->assertJsonPath('rows.0.method', 'cash')
            ->assertJsonPath('rows.0.booking.reference', $booking->reference)
            ->json('rows.0.payment_reference');

        $this->postJson("/api/v1/organizations/alpha/payments/$paymentReference/refunds", ['amount_minor' => 15_000_000])->assertCreated();

        $this->getJson($url)->assertOk()->assertJsonCount(0, 'rows');
        $this->assertSame(0, Commission::where('booking_id', $booking->id)->sole()->amount_minor);
    }

    public function test_money_to_return_is_not_shown_to_another_business_and_online_refunds_wait_for_the_provider(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');
        $this->fakeAccount($alpha);
        $booking = $this->booking($alpha);
        $payment = app(PaymentService::class)->initiateForBooking($booking, PaymentPurpose::Full, Channel::Web);
        $this->fakeGateway->setState($payment->provider_bill_id, PaymentState::Succeeded, feeMinor: 0);
        app(PaymentService::class)->applyProviderSnapshot($payment, $this->fakeGateway->fetchBill($payment->providerAccount, $payment->provider_bill_id), 'reconciliation');
        app(BookingService::class)->cancel($booking->refresh());

        Sanctum::actingAs($beta->owner->user);
        $this->getJson('/api/v1/organizations/alpha/refunds-due')->assertForbidden();
        $this->getJson('/api/v1/organizations/beta/refunds-due')->assertOk()->assertJsonCount(0, 'rows');

        Sanctum::actingAs($alpha->owner->user);
        $this->postJson("/api/v1/organizations/alpha/payments/{$payment->reference}/refunds", ['amount_minor' => 15_000_000])->assertCreated();
        // Still listed: the money has not left until the provider says so.
        $this->getJson('/api/v1/organizations/alpha/refunds-due')->assertOk()
            ->assertJsonPath('rows.0.refundable_minor', 15_000_000)
            ->assertJsonPath('rows.0.awaiting_provider_minor', 15_000_000);
    }

    public function test_a_web_customer_who_leaves_an_email_gets_the_confirmation_with_their_link(): void
    {
        $t = $this->tenant('alpha');
        $t->service->update(['deposit_minor' => 0]);

        $reference = $this->postJson(self::PUBLIC.'/bookings', $this->request($t, '2026-11-21 11:00', ['email' => 'madina@example.test']))
            ->assertCreated()->json('booking.reference');

        $customer = Customer::where('phone', '+998901234567')->sole();
        $this->assertSame('madina@example.test', $customer->email);
        $sent = NotificationDelivery::where('recipient_type', 'customer')->where('recipient_id', $customer->id)->where('channel', 'email')->where('event', 'booking_confirmed')->sole();
        $this->assertStringContainsString("/booking/$reference", $sent->body);

        // The phone number is not verified, so a later booking cannot move the address.
        $this->postJson(self::PUBLIC.'/bookings', $this->request($t, '2026-11-21 13:00', ['email' => 'someone-else@example.test']))->assertCreated();
        $this->assertSame('madina@example.test', $customer->refresh()->email);

        $this->postJson(self::PUBLIC.'/bookings', $this->request($t, '2026-11-21 14:00', ['email' => 'not-an-email']))->assertJsonValidationErrors('email');
    }

    public function test_forgetting_to_check_out_does_not_block_the_next_day(): void
    {
        $t = $this->tenant('alpha');
        $attendance = app(AttendanceService::class);
        $today = $attendance->scheduleShift($t->owner, $t->employee, $t->branch->id, CarbonImmutable::parse('2026-11-20T04:00:00Z'), CarbonImmutable::parse('2026-11-20T13:00:00Z'));
        $attendance->scheduleShift($t->owner, $t->employee, $t->branch->id, CarbonImmutable::parse('2026-11-21T04:00:00Z'), CarbonImmutable::parse('2026-11-21T13:00:00Z'));
        $attendance->checkIn($t->employee, Channel::Web);

        $this->travelTo('2026-11-21 04:02:00');
        $next = $attendance->checkIn($t->employee, Channel::Web);

        $forgotten = AttendanceRecord::where('shift_id', $today->id)->sole();
        $this->assertTrue($forgotten->auto_checked_out);
        $this->assertTrue($forgotten->checked_out_at->equalTo($today->ends_at));
        $this->assertNull($next->checked_out_at);
        $this->assertFalse($next->auto_checked_out);
    }

    public function test_an_open_check_in_is_closed_at_shift_end_once_the_grace_period_has_passed(): void
    {
        $t = $this->tenant('alpha');
        $attendance = app(AttendanceService::class);
        $shift = $attendance->scheduleShift($t->owner, $t->employee, $t->branch->id, CarbonImmutable::parse('2026-11-20T04:00:00Z'), CarbonImmutable::parse('2026-11-20T13:00:00Z'));
        $record = $attendance->checkIn($t->employee, Channel::Web);

        $this->travelTo('2026-11-20 15:30:00'); // working late is still possible
        $this->artisan('attendance:close-forgotten');
        $this->assertNull($record->refresh()->checked_out_at);

        $this->travelTo('2026-11-20 16:05:00');
        $this->artisan('attendance:close-forgotten');
        $this->assertTrue($record->refresh()->checked_out_at->equalTo($shift->ends_at));
        $this->assertTrue($record->auto_checked_out);
    }
}
