<?php

namespace App\Domain\Payments\Gateways;

use InvalidArgumentException;

class GatewayRegistry
{
    /** @var array<string, PaymentGateway> */
    private array $gateways = [];

    public function register(PaymentGateway $gateway): void
    {
        $this->gateways[$gateway->code()] = $gateway;
    }

    public function has(string $code): bool
    {
        return isset($this->gateways[$code]);
    }

    public function for(string $code): PaymentGateway
    {
        return $this->gateways[$code] ?? throw new InvalidArgumentException("Unknown payment provider [$code].");
    }
}
