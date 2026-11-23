<?php

use App\Domain\Shared\DomainException;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The web pages call the API with the signed-in session, so no token is kept in the browser.
        $middleware->statefulApi();
        $middleware->web(append: [SetLocale::class]);
        $middleware->api(append: [SetLocale::class]);
        $middleware->redirectGuestsTo(fn () => route('staff.login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Business-rule violations have one JSON shape across the whole API.
        $exceptions->dontReport(DomainException::class);
        $exceptions->render(fn (DomainException $e) => response()->json(
            ['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]], $e->status,
        ));
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
