<?php

use App\Helpers\ErrorPage;
use App\Http\Middleware\HttpRedirectMiddleware;
use App\Http\Middleware\VerifyApiToken;
use App\Logging\RepeatedErrors;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->registered(fn ($app) => $app->usePublicPath(path: realpath(base_path('public_html'))))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(HttpRedirectMiddleware::class);
        $middleware->alias(['api.token' => VerifyApiToken::class]);
        // Filament's download routes for exports and imports send guests to a "login" route, which the site doesn't have.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('filament/*') ? route('filament.admin.auth.login') : null);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // A request without a token gets a 401, not a redirect to a "login" route, which the site doesn't have.
        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $e) => $request->is('api/*') || $request->expectsJson());
        $exceptions->dontReportWhen(fn (Throwable $e) => RepeatedErrors::isRepeated($e));
        $exceptions->render(fn (HttpExceptionInterface $e, Request $request) => ErrorPage::render($e, $request));
    })->create();
