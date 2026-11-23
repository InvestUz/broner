<?php

return [
    // Minutes after a shift starts before an arrival counts as late and managers are alerted.
    'late_grace_minutes' => env('WORKFORCE_LATE_GRACE_MINUTES', 10),

    // Minutes after a shift ends before someone who never checked out is checked out automatically.
    'auto_checkout_after_minutes' => env('WORKFORCE_AUTO_CHECKOUT_AFTER_MINUTES', 180),
];
