<?php

namespace App\Domain\Telegram;

use App\Domain\Shared\DomainException;

/** Bound until a model provider is chosen and its SDK is added to the project. */
class UnconfiguredAnalyticsAssistant implements AnalyticsAssistant
{
    public function answer(string $question, array $authorizedData, string $locale): string
    {
        throw new DomainException('analytics.not_configured', 'AI analytics is not set up yet.', 503);
    }
}
