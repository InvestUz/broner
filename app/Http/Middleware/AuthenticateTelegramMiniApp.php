<?php

namespace App\Http\Middleware;

use App\Domain\Shared\DomainException;
use App\Domain\Telegram\InitDataValidator;
use App\Domain\Telegram\Models\TelegramBot;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a Mini App request from the raw initData the client sends in
 *   Authorization: tma <initData>
 * It is verified with the bot's token on every request; nothing the client
 * says about who it is gets trusted otherwise.
 */
class AuthenticateTelegramMiniApp
{
    public function __construct(private readonly InitDataValidator $validator) {}

    public function handle(Request $request, Closure $next): Response
    {
        $bot = TelegramBot::where('public_id', $request->route('botPublicId'))->where('is_active', true)->first();
        $header = (string) $request->header('Authorization', '');

        if (! $bot || ! str_starts_with($header, 'tma ')) {
            throw new DomainException('telegram.init_data_invalid', 'Telegram session could not be verified.', 401);
        }

        $user = $this->validator->validate(substr($header, 4), $bot->token, (int) config('telegram.init_data_max_age'));

        // Controller actions are shared with the public web routes, which have no bot segment.
        $request->route()->forgetParameter('botPublicId');
        $request->attributes->set('telegram_bot', $bot);
        $request->attributes->set('telegram_user', $user);

        return $next($request);
    }
}
