<?php

namespace App\Domain\Telegram;

use App\Domain\Shared\DomainException;

/**
 * Validates Telegram Mini App initData as specified in
 * https://core.telegram.org/bots/webapps#validating-data-received-via-the-mini-app
 *
 *   data_check_string = all fields except "hash", sorted by key, "key=value" joined by "\n"
 *   secret_key        = HMAC_SHA256(key: "WebAppData", message: bot_token)
 *   expected hash     = hex(HMAC_SHA256(key: secret_key, message: data_check_string))
 */
class InitDataValidator
{
    /**
     * @return array{id: int, first_name?: string, last_name?: string, username?: string, language_code?: string}
     *
     * @throws DomainException with status 401 when the data is forged, malformed or too old
     */
    public function validate(string $initData, string $botToken, int $maxAgeSeconds): array
    {
        $fields = [];
        foreach (explode('&', $initData) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if ($key !== '') {
                $fields[urldecode($key)] = urldecode($value);
            }
        }

        $hash = $fields['hash'] ?? '';
        unset($fields['hash']);
        ksort($fields);
        $checkString = implode("\n", array_map(fn ($k, $v) => "$k=$v", array_keys($fields), $fields));

        $secretKey = hash_hmac('sha256', $botToken, 'WebAppData', true);
        if ($hash === '' || ! hash_equals(hash_hmac('sha256', $checkString, $secretKey), $hash)) {
            throw new DomainException('telegram.init_data_invalid', 'Telegram session could not be verified.', 401);
        }

        $age = time() - (int) ($fields['auth_date'] ?? 0);
        if ($age > $maxAgeSeconds || $age < -60) {
            throw new DomainException('telegram.init_data_expired', 'Telegram session has expired. Reopen the app.', 401);
        }

        $user = json_decode($fields['user'] ?? '', true);
        if (! is_array($user) || ! is_int($user['id'] ?? null)) {
            throw new DomainException('telegram.init_data_invalid', 'Telegram session has no user.', 401);
        }

        return $user;
    }
}
