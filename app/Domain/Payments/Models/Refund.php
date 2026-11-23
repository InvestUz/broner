<?php

namespace App\Domain\Payments\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Refund extends Model
{
    protected $guarded = [];

    protected $casts = ['amount_minor' => 'integer'];

    protected static function booted(): void
    {
        static::creating(fn (self $r) => $r->reference ??= (string) Str::uuid());
    }
}
