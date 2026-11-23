<?php

namespace App\Domain\Shared;

/** Display helper. Amounts are integer minor units everywhere; no floats are involved here either. */
final class Money
{
    public static function format(int $minor, string $currency): string
    {
        $whole = number_format(intdiv($minor, 100), 0, '', ' ');
        $fraction = $minor % 100;

        return $whole.($fraction ? sprintf('.%02d', $fraction) : '').' '.$currency;
    }
}
