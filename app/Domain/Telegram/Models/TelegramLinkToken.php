<?php

namespace App\Domain\Telegram\Models;

use Illuminate\Database\Eloquent\Model;

class TelegramLinkToken extends Model
{
    protected $guarded = [];

    protected $hidden = ['token_hash'];

    protected $casts = ['expires_at' => 'datetime', 'used_at' => 'datetime'];
}
