<?php

namespace App\Domain\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;

/** One payment a business made to the platform for using it, and the period that payment covers. */
class SubscriptionPayment extends Model
{
    protected $guarded = [];

    protected $casts = ['amount_minor' => 'integer', 'months' => 'integer', 'period_from' => 'date', 'period_to' => 'date'];
}
