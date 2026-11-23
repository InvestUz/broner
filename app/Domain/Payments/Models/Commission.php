<?php

namespace App\Domain\Payments\Models;

use Illuminate\Database\Eloquent\Model;

class Commission extends Model
{
    protected $guarded = [];

    protected $casts = ['amount_minor' => 'integer', 'base_minor' => 'integer'];
}
