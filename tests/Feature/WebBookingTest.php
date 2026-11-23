<?php

namespace Tests\Feature;

use App\Domain\Booking\Models\Service;

class WebBookingTest extends IntegrationTestCase
{
    public function test_customer_books_on_the_web_and_starts_checkout(): void
    {
        $t = $this->tenant('alpha');
        $this->fakeAccount($t);
        $query = ['branch_id' => $t->branch->id, 'service_id' => $t->service->id, 'employee_id' => $t->employee->id];

        $this->getJson('/api/v1/public/alpha/catalog')->assertOk()
            ->assertJsonPath('services.0.price_minor', 15_000_000)
            ->assertJsonPath('employees.0.id', $t->employee->id);

        $slots = $this->getJson('/api/v1/public/alpha/slots?'.http_build_query($query + ['date' => '2026-11-21']))->assertOk()->json('slots');
        $this->assertCount(9, $slots); // 09:00–18:00, one-hour service

        $customer = ['name' => 'Dilnoza', 'phone' => '+998901234567'];
        $booking = $this->postJson('/api/v1/public/alpha/bookings', $query + $customer + ['starts_at' => $slots[0]])->assertCreated()
            ->assertJsonPath('booking.channel', 'web')
            ->assertJsonPath('booking.status', 'pending') // deposit required
            ->assertJsonPath('booking.payment_status', 'unpaid')
            ->assertJsonPath('booking.outstanding_minor', 15_000_000)
            ->json('booking');

        // The slot is gone for everyone, on every channel.
        $this->assertCount(8, $this->getJson('/api/v1/public/alpha/slots?'.http_build_query($query + ['date' => '2026-11-21']))->json('slots'));
        $this->postJson('/api/v1/public/alpha/bookings', $query + ['name' => 'Other', 'phone' => '+998907654321', 'starts_at' => $slots[0]])
            ->assertStatus(422)->assertJsonPath('error.code', 'booking.slot_taken');

        $payment = $this->postJson("/api/v1/public/bookings/{$booking['reference']}/payments", ['purpose' => 'deposit', 'return_url' => 'https://alpha.example/thanks'])
            ->assertCreated()
            ->assertJsonPath('payment.amount_minor', 5_000_000)
            ->assertJsonPath('payment.state', 'pending')
            ->json('payment');
        $this->assertStringStartsWith('https://pay.fake.test/', $payment['payment_url']);
        $this->assertDatabaseHas('payments', ['reference' => $payment['reference'], 'channel' => 'web', 'purpose' => 'deposit']);

        // Coming back from the checkout page (the browser redirect) proves nothing and changes nothing.
        $this->getJson("/api/v1/public/payments/{$payment['reference']}")->assertOk()
            ->assertJsonPath('payment.state', 'pending')
            ->assertJsonPath('booking.payment_status', 'unpaid')
            ->assertJsonPath('booking.status', 'pending');

        // Asking again resumes the abandoned checkout instead of opening a second bill.
        $again = $this->postJson("/api/v1/public/bookings/{$booking['reference']}/payments", ['purpose' => 'deposit'])->assertCreated()->json('payment');
        $this->assertSame($payment['reference'], $again['reference']);
        $this->assertSame(1, $this->fakeGateway->createCalls);
    }

    public function test_booking_without_a_deposit_is_confirmed_immediately(): void
    {
        $t = $this->tenant('alpha');
        $free = Service::create(['organization_id' => $t->org->id, 'name' => 'Consultation', 'duration_minutes' => 30, 'price_minor' => 2_000_000]);

        $this->postJson('/api/v1/public/alpha/bookings', [
            'branch_id' => $t->branch->id, 'service_id' => $free->id, 'employee_id' => $t->employee->id,
            'starts_at' => '2026-11-21T06:00:00Z', 'name' => 'Dilnoza', 'phone' => '+998901234567',
        ])->assertCreated()->assertJsonPath('booking.status', 'confirmed');
    }

    public function test_another_organizations_service_cannot_be_booked(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');

        $this->postJson('/api/v1/public/alpha/bookings', [
            'branch_id' => $alpha->branch->id, 'service_id' => $beta->service->id, 'employee_id' => $alpha->employee->id,
            'starts_at' => '2026-11-21T06:00:00Z', 'name' => 'Dilnoza', 'phone' => '+998901234567',
        ])->assertStatus(422)->assertJsonPath('error.code', 'booking.invalid_selection');

        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_online_payment_is_refused_cleanly_when_no_provider_is_configured(): void
    {
        $t = $this->tenant('alpha');
        $booking = $this->booking($t);

        $this->postJson("/api/v1/public/bookings/{$booking->reference}/payments", ['purpose' => 'full'])
            ->assertStatus(409)->assertJsonPath('error.code', 'payment.provider_not_configured');
    }
}
