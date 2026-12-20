<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * resources/views/vendor/filament-panels/components/layout/base.blade.php is a fork of Filament's base
 * layout that differs only in how it prints <title>. If a Filament update changes the vendor file, this
 * fails: copy the new vendor file and apply the same two changes again.
 */
class FilamentLayoutOverrideTest extends TestCase
{
    private const HOOK = <<<'BLADE'
        {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::HEAD_START, scopes: $livewire?->getRenderHookScopes()) }}

BLADE;

    private const FORKED_HOOK = <<<'BLADE'
        @php
            $headStart = \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::HEAD_START, scopes: $livewire?->getRenderHookScopes());
        @endphp

        {{ $headStart }}

BLADE;

    private const TITLE = <<<'BLADE'
        <title>
            {{ filled($title) ? "{$title} - " : null }} {{ $brandName }}
        </title>

BLADE;

    private const FORKED_TITLE = <<<'BLADE'
        {{-- The site's SEO tags (HEAD_START) carry their own <title>: print Filament's only when they don't, so a page has one. --}}
        @unless (str_contains((string) $headStart, '<title'))
            <title>
                {{ filled($title) ? "{$title} - " : null }} {{ $brandName }}
            </title>
        @endunless

BLADE;

    public function test_override_matches_the_vendor_layout_apart_from_the_title(): void
    {
        $root = dirname(__DIR__, 2);
        $vendor = file_get_contents($root . '/vendor/filament/filament/resources/views/components/layout/base.blade.php');
        $fork = file_get_contents($root . '/resources/views/vendor/filament-panels/components/layout/base.blade.php');

        $this->assertSame(1, substr_count($fork, self::FORKED_HOOK));
        $this->assertSame(1, substr_count($fork, self::FORKED_TITLE));

        $reverted = preg_replace('/\A\{\{--.*?--\}\}\n/', '', $fork, 1);
        $reverted = str_replace([self::FORKED_HOOK, self::FORKED_TITLE], [self::HOOK, self::TITLE], $reverted);

        $this->assertSame($vendor, $reverted);
    }
}
