<?php

namespace App\Domain\Payments\Models;

use Illuminate\Database\Eloquent\Model;

class ReconciliationRun extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['unmatched' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
}
