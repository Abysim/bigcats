<?php

namespace App\Helpers;

use App\Filament\App\Pages\ForbiddenPage;
use App\Filament\App\Pages\PageNotFoundPage;
use Filament\Facades\Filament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The site's 404 and 403 pages at the address that was asked for, with that code. The error-pages package redirects
 * to /404 instead; it does so only in the panels that have its plugin, now the admin panel alone.
 */
class ErrorPage
{
    private const PAGES = [403 => ForbiddenPage::class, 404 => PageNotFoundPage::class];

    /** Null leaves the answer to the package (in the admin panel) or to Laravel (for other codes). */
    public static function render(HttpExceptionInterface $exception, Request $request): ?Response
    {
        $code = $exception->getStatusCode();
        $page = self::PAGES[$code] ?? null;
        $admin = Filament::getPanel('admin')->getPath();
        if ($page === null || $request->is($admin, "$admin/*")) {
            return null;
        }

        if ($request->hasHeader('X-Livewire')) {
            // Not redirect(): inside a component that is Livewire's own.
            return new RedirectResponse(route("filament.app.pages.$code"));
        }
        if ($request->expectsJson()) {
            return new JsonResponse(['message' => Response::$statusTexts[$code]], $code);
        }

        if (! $request->isMethodSafe()) {
            return null; // Livewire refuses to draw a page on its own address, which takes only POST
        }

        // Already so on the site's own routes, but not on those of the packages.
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::bootCurrentPanel();

        return app()->call([app($page), '__invoke']);
    }
}
