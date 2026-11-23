<?php

namespace App\Domain\Payments;

enum PaymentMethod: string
{
    case Online = 'online';
    case Cash = 'cash';
    case CardTerminal = 'card_terminal';
    case BankTransfer = 'bank_transfer';

    public function isOffline(): bool
    {
        return $this !== self::Online;
    }
}
