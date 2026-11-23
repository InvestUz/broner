<?php

namespace App\Domain\Booking\Models;

use App\Domain\Shared\Channel;
use Illuminate\Database\Eloquent\Model;

class Feedback extends Model
{
    protected $table = 'feedback';

    protected $guarded = [];

    protected $casts = ['rating' => 'integer', 'channel' => Channel::class];
}
