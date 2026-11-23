<?php

namespace App\Domain\Payments\Models;

use Illuminate\Database\Eloquent\Model;

class LedgerEntry extends Model
{
    use AppendOnly;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['debit_minor' => 'integer', 'credit_minor' => 'integer'];
}
