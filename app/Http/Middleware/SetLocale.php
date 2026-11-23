<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Picks the language of the website for this visitor: the one they chose with
 * the switcher (kept in a cookie), otherwise the best match for their
 * browser's languages, otherwise Uzbek.
 */
class SetLocale
{
    public const COOKIE = 'locale';

    /** @var list<string> the first one is the default */
    public const SUPPORTED = ['uz', 'ru', 'en'];

    public function handle(Request $request, Closure $next): Response
    {
        $chosen = $request->cookie(self::COOKIE);

        app()->setLocale(in_array($chosen, self::SUPPORTED, true)
            ? $chosen
            : $request->getPreferredLanguage(self::SUPPORTED));

        return $next($request);
    }
}
