<?php

namespace App\Logging;

use Illuminate\Cache\RateLimiting\Limit;
use Throwable;

/**
 * How often the same error is written to the log. The same means of the same kind, from the same place in the code, so
 * that a frequent error doesn't hide another one: Laravel's own key is the class alone, one for all database errors.
 */
class RepeatedErrors
{
    private const PER_HOUR = 10;

    public static function limit(Throwable $e): Limit
    {
        // An error in a page's template comes wrapped in a ViewException or several.
        while ($e->getPrevious() !== null) {
            $e = $e->getPrevious();
        }

        return Limit::perHour(self::PER_HOUR)->by(implode('|', [
            'error-log', $e::class, $e->getCode(), $e->getFile(), $e->getLine(), self::siteCode($e),
        ]));
    }

    /** Where the site's own code led to the error: the packages report many different errors from one line. */
    private static function siteCode(Throwable $e): string
    {
        foreach ($e->getTrace() as $frame) {
            $file = $frame['file'] ?? '';
            if (str_starts_with($file, base_path()) && ! str_starts_with($file, base_path('vendor'))) {
                return $file . ':' . ($frame['line'] ?? 0);
            }
        }

        return '';
    }
}
