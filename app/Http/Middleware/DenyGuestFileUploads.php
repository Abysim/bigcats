<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards Livewire's temporary upload endpoint (/livewire/upload-file).
 *
 * The public pages are Filament pages, so any visitor can ask them for a
 * signed upload URL. Nothing public has an upload field, so only signed-in
 * users may actually upload. Wired up in config/livewire.php.
 *
 * "Signed in" is enough today because /admin is the only login and it admits
 * only users who pass canAccessPanel(). If a public login or sign-up is ever
 * added, tighten this check or give those users their own upload path.
 *
 * Returns the 403 directly instead of abort(403): the error-pages plugin turns
 * aborted 403s into a redirect to the /403 page, which is wrong for an endpoint.
 */
class DenyGuestFileUploads
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check()) {
            return response()->json(['message' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
