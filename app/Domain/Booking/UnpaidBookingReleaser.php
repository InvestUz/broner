<?php

namespace App\Domain\Booking;

use App\Domain\Booking\Models\Booking;
use App\Domain\Payments\Models\Payment;
use App\Domain\Payments\PaymentService;
use App\Domain\Shared\DomainException;
use Carbon\CarbonImmutable;

/**
 * Gives a time back when nobody is going to use it: a booking that needed a
 * prepayment and did not get one within the hold period, or any booking still
 * unconfirmed when its time arrives.
 *
 * The open checkout is cancelled at the provider first. If the provider says
 * it is already paid or being paid, the booking is left alone, so a customer
 * who is paying right now never loses the time they are paying for.
 */
class UnpaidBookingReleaser
{
    public function __construct(private readonly BookingService $bookings, private readonly PaymentService $payments) {}

    /** @return int number of bookings released */
    public function release(): int
    {
        $now = CarbonImmutable::now();
        $holdExpired = $now->subMinutes((int) config('booking.unpaid_hold_minutes'));
        $released = 0;

        Booking::where('status', BookingStatus::Pending)
            ->where(fn ($q) => $q->where('starts_at', '<=', $now)
                ->orWhere(fn ($q) => $q->where('requires_approval', false)->where('paid_minor', 0)->where('created_at', '<', $holdExpired)))
            ->each(function (Booking $booking) use (&$released) {
                foreach ($booking->payments->filter(fn (Payment $p) => $p->state->isOpen()) as $payment) {
                    try {
                        $this->payments->cancel($payment);
                    } catch (DomainException) {
                        // The provider is taking or has taken the money; its state has been applied.
                    }
                }

                $booking->refresh();
                $stillOpen = $booking->payments()->get()->contains(fn (Payment $p) => $p->state->isOpen());
                if ($booking->status === BookingStatus::Pending && ! $stillOpen) {
                    $this->bookings->cancel($booking);
                    $released++;
                }
            });

        return $released;
    }
}
