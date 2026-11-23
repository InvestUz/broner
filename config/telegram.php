<?php

// Bot tokens are per bot, stored encrypted in telegram_bots.
return [
    'api_base' => env('TELEGRAM_API_BASE', 'https://api.telegram.org'),
    // How old Mini App initData may be before the user has to reopen the app.
    'init_data_max_age' => env('TELEGRAM_INIT_DATA_MAX_AGE', 3600),
];
