<?php

namespace App\Logging;

use Illuminate\Cache\RateLimiter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Throwable;

/**
 * How often the same error is written to the log. The same means of the same kind, from the same place in the code, so
 * that a frequent error doesn't hide another one.
 *
 * Not Laravel's Exceptions::throttle(): it counts in the site's cache, which is in the database, so with the database down
 * every error would be written. These counts are in files. The other limits stay in the database: they count by visitor,
 * and the file cache never deletes what has expired. Here the kinds are few, and their files are used again.
 */
class RepeatedErrors
{
    private const PER_HOUR = 10;

    public static function isRepeated(Throwable $e): bool
    {
        // Not a failure here either: the error is written then.
        return rescue(fn (): bool => ! self::mayWrite(self::kind($e)), rescue: false, report: false);
    }

    /** Counts a line of this kind for the log. The kinds must come from the code, never from what a request holds. */
    public static function mayWrite(string $kind): bool
    {
        return rescue(
            fn (): bool => (new RateLimiter(Cache::store(config('logging.counts_store'))))
                ->attempt("log|$kind", self::PER_HOUR, fn (): bool => true, 3600),
            rescue: true, // better too much in the log than nothing
            report: false,
        );
    }

    public static function kind(Throwable $e): string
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

        return implode('|', [$e::class, $e->getCode(), $e->getFile(), $e->getLine(), self::siteCode($e), $query]);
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
            if (self::isSiteCode($frame['file'] ?? '')) {
                return $frame['file'] . ':' . ($frame['line'] ?? 0);
            }
        }

        return '';
    }

    public static function isSiteCode(string $file): bool
    {
        return str_starts_with($file, base_path()) && ! str_starts_with($file, base_path('vendor'));
    }
}
