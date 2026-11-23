<?php

namespace App\Domain\Telegram;

use App\Domain\Shared\DomainException;
use App\Domain\Telegram\Models\TelegramBot;
use App\Domain\Telegram\Models\TelegramLinkToken;
use App\Domain\Telegram\Models\TelegramStaffLink;
use App\Domain\Tenancy\Models\Membership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Staff rights in Telegram come from exactly one place: a link created by
 * redeeming a one-time token that an already-authenticated staff member
 * generated in the web application. A username, a chat id or a deep-link
 * parameter alone never proves membership.
 */
class TelegramLinkService
{
    public const TOKEN_TTL_MINUTES = 10;

    /** Returns the plain token once; only its hash is stored. */
    public function issueToken(Membership $membership): string
    {
        $token = Str::random(40);
        TelegramLinkToken::create([
            'organization_id' => $membership->organization_id,
            'membership_id' => $membership->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addMinutes(self::TOKEN_TTL_MINUTES),
        ]);

        return $token;
    }

    public function redeem(string $token, TelegramBot $bot, int $telegramUserId): TelegramStaffLink
    {
        return DB::transaction(function () use ($token, $bot, $telegramUserId) {
            $record = TelegramLinkToken::where('token_hash', hash('sha256', $token))->lockForUpdate()->first();

            $valid = $record && $record->used_at === null && $record->expires_at->isFuture()
                // A tenant's own bot only ever links that tenant's staff.
                && ($bot->organization_id === null || $bot->organization_id === $record->organization_id);
            $membership = $valid ? Membership::where('is_active', true)->find($record->membership_id) : null;

            if (! $membership) {
                throw new DomainException('telegram.link_invalid', 'This link code is invalid or has expired.');
            }

            $record->update(['used_at' => now()]);
            // Re-linking replaces any earlier link for this staff member.
            TelegramStaffLink::where('membership_id', $membership->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);

            return TelegramStaffLink::create([
                'organization_id' => $membership->organization_id,
                'membership_id' => $membership->id,
                'telegram_bot_id' => $bot->id,
                'telegram_user_id' => $telegramUserId,
                'linked_at' => now(),
            ]);
        });
    }

    public function revoke(Membership $membership): int
    {
        return TelegramStaffLink::where('membership_id', $membership->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    /**
     * The staff membership this Telegram user may act as on this bot, if any.
     * Re-checked on every update, so deactivating a membership or revoking a
     * link takes effect immediately.
     */
    public function staffMembership(TelegramBot $bot, int $telegramUserId, ?int $organizationId = null): ?Membership
    {
        $link = TelegramStaffLink::where('telegram_bot_id', $bot->id)
            ->where('telegram_user_id', $telegramUserId)
            ->whereNull('revoked_at')
            ->when($bot->organization_id ?? $organizationId, fn ($q, $id) => $q->where('organization_id', $id))
            ->whereHas('membership', fn ($q) => $q->where('is_active', true))
            ->latest('linked_at')
            ->first();

        return $link?->membership;
    }
}
