<?php

namespace App\Domain\Payments\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentStateTransition extends Model
{
    use AppendOnly;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['meta' => 'array'];
}
