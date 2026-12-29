<?php

namespace App\Http\Middleware;

use App\Logging\RepeatedErrors;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifyApiToken
{
    /**
     * Guard internal endpoints with a shared bearer token.
     *
     * $name picks the token: config("services.$name.token"), e.g. `api.token:mcp` (MCP_API_TOKEN).
     * Fail-closed (rejects when the server token is unset) and uses a timing-safe compare so the
     * token can't be recovered byte-by-byte from response timing.
     */
    public function handle(Request $request, Closure $next, string $name): Response
    {
        $expected = config("services.$name.token");
        $provided = $request->bearerToken();

        if (!is_string($expected) || $expected === ''
            || !is_string($provided)
            || !hash_equals($expected, $provided)
        ) {
            // Anyone can send these: the first ones of each hour are enough.
            if (RepeatedErrors::mayWrite("api-token|$name")) {
                Log::warning("api token ($name) rejected: " . json_encode([
                    'ip' => $request->ip(),
                    // Logs come back through the MCP logs tool, so keep them short.
                    'ua' => mb_substr((string) preg_replace('/[^\x20-\x7E]/', '?', (string) $request->userAgent()), 0, 120),
                    'path' => mb_substr($request->path(), 0, 120),
                ], JSON_UNESCAPED_UNICODE));
            }

            return response()->json(['error' => 'Unauthorized'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        return $next($request);
    }
}
