<?php

namespace App\Domain\Workforce;

enum TaskStatus: string
{
    case Assigned = 'assigned';
    case InProgress = 'in_progress';
    case Done = 'done';
    case Cancelled = 'cancelled';

    public function isOpen(): bool
    {
        return $this === self::Assigned || $this === self::InProgress;
    }
}
