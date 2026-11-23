<?php

return [
    // How far ahead a visit may be booked.
    'max_days_ahead' => env('BOOKING_MAX_DAYS_AHEAD', 90),

    // How long a booking that needs a prepayment keeps its time without one.
    // After this it is cancelled and the time goes back on offer.
    'unpaid_hold_minutes' => env('BOOKING_UNPAID_HOLD_MINUTES', 30),
];
