<?php

namespace App\Domain\Notifications\Models;

use App\Domain\Notifications\NotificationChannel;
use App\Domain\Notifications\NotificationEvent;
use Illuminate\Database\Eloquent\Model;

class NotificationDelivery extends Model
{
    protected $guarded = [];

    protected $casts = [
        'event' => NotificationEvent::class,
        'channel' => NotificationChannel::class,
        'sent_at' => 'datetime',
        'read_at' => 'datetime',
        'keyboard' => 'array',
    ];
}
