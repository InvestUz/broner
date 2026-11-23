<?php

namespace App\Domain\Payments\Models;

use LogicException;

/** Model-level guard for audit tables. The database rejects UPDATE and DELETE as well. */
trait AppendOnly
{
    protected static function bootAppendOnly(): void
    {
        static::updating(fn () => throw new LogicException(static::class.' is append-only.'));
        static::deleting(fn () => throw new LogicException(static::class.' is append-only.'));
    }
}
