<?php

namespace App\Helpers;

use Filament\Livewire\GlobalSearch;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\Livewire;

use function Livewire\before;

/**
 * What a visitor's request to a page's component may hold. Livewire itself sets no limits and lets the browser call any
 * public method. The numbers are far above what the pages send; signed-in users (the admin) have none.
 */
class LivewireLimits
{
    private const COMPONENTS = 10;

    /** Quick clicks while a request is on its way go together in the next one. */
    private const CALLS = 50;

    private const UPDATES = 20;

    /** The methods that the public pages and widgets call. A new wire:click or $wire.method() there needs its method here. */
    private const METHODS = ['gotoPage', 'nextPage', 'previousPage', 'loadMore'];

    public static function register(): void
    {
        Livewire::listen('request', function (array $components): void {
            abort_if(Auth::guest() && self::isTooMuch($components), 400);
        });

        // Before Livewire's own handling of events and uploads.
        before('call', function (Component $component, string $method, mixed $params): void {
            abort_if(
                Auth::guest() && self::isPublic($component) && ! self::isAllowed($component, $method, $params),
                400
            );
        });
    }

    /** Of the public pages: their own components and the search, which sends no calls. */
    private static function isPublic(Component $component): bool
    {
        return $component instanceof GlobalSearch || str_starts_with($component::class, 'App\\Filament\\App\\');
    }

    private static function isAllowed(Component $component, string $method, mixed $params): bool
    {
        return in_array($method, self::METHODS, true)
            && method_exists($component, $method)
            && ($method !== 'gotoPage' || isset($params[0]));
    }

    private static function isTooMuch(array $components): bool
    {
        return count($components) > self::COMPONENTS
            || array_sum(array_map(fn (array $component): int => count($component['calls']), $components)) > self::CALLS
            // With what is inside them: the pages send only single values.
            || array_sum(array_map(fn (array $component): int => count($component['updates'], COUNT_RECURSIVE), $components)) > self::UPDATES;
    }
}
