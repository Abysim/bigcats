<?php

namespace App\Logging;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\QueryException;
use Livewire\Livewire;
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
        $query = '';
        while (true) {
            if ($e instanceof QueryException) {
                $query = self::component() . '|' . self::queryNames($e);
            }
            // An error in a page's template comes wrapped in a ViewException or several.
            if ($e->getPrevious() === null) {
                break;
            }
            $e = $e->getPrevious();
        }

        return Limit::perHour(self::PER_HOUR)->by(implode('|', [
            'error-log', $e::class, $e->getCode(), $e->getFile(), $e->getLine(), self::siteCode($e), $query,
        ]));
    }

    /**
     * The tables and columns in a query: the database reports all its errors from one line. Only their names, each once,
     * so that values and the number of conditions, which a visitor can change, make no new kinds of errors.
     */
    private static function queryNames(QueryException $e): string
    {
        preg_match_all('/`(\w+)`/', $e->getSql(), $names);

        return implode(',', array_unique($names[1]));
    }

    /**
     * The page or widget that was being shown: Filament's tables all lead to the database through the same code. Only for
     * queries: any other error in Livewire's or Filament's code is one error, whichever component it happens in.
     */
    private static function component(): string
    {
        $component = Livewire::current();

        return is_object($component) ? $component::class : '';
    }

    /** Where the site's code or a template led to the error: the packages report many different errors from one line. */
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
