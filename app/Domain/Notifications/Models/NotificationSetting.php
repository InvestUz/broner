<?php

namespace App\Domain\Notifications\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationSetting extends Model
{
    protected $guarded = [];

    protected $casts = ['enabled' => 'boolean'];
}
