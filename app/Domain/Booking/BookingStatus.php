<?php

namespace App\Domain\Booking;

enum BookingStatus: string
{
    case Pending = 'pending';       // awaiting the required prepayment
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';
    case Completed = 'completed';
}
