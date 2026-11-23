<?php

namespace App\Domain\Telegram;

use App\Domain\Shared\DomainException;

/**
 * Answers an owner's free-form question from figures they are already
 * authorized to see. The caller gathers the data; an implementation must
 * answer from that data only and never query anything itself.
 */
interface AnalyticsAssistant
{
    /**
     * @param  array<string, mixed>  $authorizedData  reports scoped to the asker's organization
     *
     * @throws DomainException when no model provider is configured
     */
    public function answer(string $question, array $authorizedData, string $locale): string;
}
