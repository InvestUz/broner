<?php

// Platform-level provider settings only. Merchant credentials are per tenant,
// stored encrypted in payment_provider_accounts, and never placed in config or env.
return [
    // Whether the platform takes money from the businesses' customers at all: online checkout and
    // prepayments. Off, a booking never asks for money; staff can still note what was paid at the desk.
    'customer_payments' => (bool) env('CUSTOMER_PAYMENTS_ENABLED', false),

    'tezcheck' => [
        'base_url' => env('TEZCHECK_BASE_URL', 'https://api.tezcheck.uz/api/merchant/v1'),
        'timeout' => env('TEZCHECK_TIMEOUT', 10),
    ],
];
