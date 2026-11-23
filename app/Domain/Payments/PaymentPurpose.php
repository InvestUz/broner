<?php

namespace App\Domain\Payments;

enum PaymentPurpose: string
{
    case Full = 'full';
    case Deposit = 'deposit';
    case Partial = 'partial';
}
