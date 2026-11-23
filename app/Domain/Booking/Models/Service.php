<?php

namespace App\Domain\Booking\Models;

use Illuminate\Database\Eloquent\Model;

class Service extends Model
{
    protected $guarded = [];

    protected $casts = ['is_active' => 'boolean'];
}
