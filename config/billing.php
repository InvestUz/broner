<?php

return [
    // Days a paid business keeps taking bookings after its paid period ends.
    'grace_days' => env('BILLING_GRACE_DAYS', 3),

    /*
     * The platform's own account with a payment provider, used only to receive
     * subscription payments from businesses. Leave the provider empty and
     * owners are told to pay by contacting the platform instead.
     */
    'provider' => env('BILLING_PROVIDER'), // tezcheck
    'mode' => env('BILLING_MODE', 'live'), // live | test
    'api_key' => env('BILLING_API_KEY'),
    'webhook_secret' => env('BILLING_WEBHOOK_SECRET'),
    'cash_desk_code' => env('BILLING_CASH_DESK_CODE'),
];
