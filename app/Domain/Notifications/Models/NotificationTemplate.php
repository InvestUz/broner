<?php

namespace App\Domain\Notifications\Models;

use Illuminate\Database\Eloquent\Model;

/** A tenant's override of a built-in template. Placeholders use the :name form. */
class NotificationTemplate extends Model
{
    protected $guarded = [];
}
