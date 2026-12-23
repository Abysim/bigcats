<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * public_html/build is tracked: a deploy brings it from GitHub and nothing is built on the server. So the committed
 * manifest must name every Vite entry and only files that are committed with it.
 */
class BuildManifestTest extends TestCase
{
    public function test_the_committed_build_has_every_entry_and_its_files(): void
    {
        $root = dirname(__DIR__, 2);
        $manifest = json_decode((string) @file_get_contents("$root/public_html/build/manifest.json"), true);
        $this->assertIsArray($manifest, 'public_html/build/manifest.json is missing: run npm run build and commit public_html/build');

        preg_match('/input:\s*\[([^\]]*)\]/', (string) file_get_contents("$root/vite.config.js"), $m);
        preg_match_all("/'([^']+)'/", $m[1] ?? '', $inputs);
        $this->assertNotEmpty($inputs[1]);
        foreach ($inputs[1] as $input) {
            $this->assertArrayHasKey($input, $manifest, "$input is not in the build: run npm run build");
        }
        foreach ($manifest as $entry) {
            foreach ([$entry['file'], ...($entry['css'] ?? [])] as $file) {
                $this->assertFileExists("$root/public_html/build/$file");
            }
        }
    }

    /** The menu "Головна" stopped opening because the build was older than its styles. */
    public function test_the_committed_build_has_the_themes_own_styles(): void
    {
        $root = dirname(__DIR__, 2);
        $manifest = json_decode((string) @file_get_contents("$root/public_html/build/manifest.json"), true);
        $source = 'resources/css/filament/app/theme.css';
        $built = (string) @file_get_contents("$root/public_html/build/" . ($manifest[$source]['file'] ?? ''));

        $css = preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents("$root/$source"));
        // Only what stands before a "{": not the imported paths or values such as 0.5rem.
        preg_match_all('/[^{};]+(?=\{)/', $css, $selectors);
        preg_match_all('/\.[a-z][\w-]*(?:::?[a-z-]+)?/', implode("\n", $selectors[0]), $m);
        $this->assertContains('.fi-topbar-dropdown:hover', $m[0]);
        // The minifier writes these four with one colon and leaves the rest (::placeholder, ::marker) as they are.
        $short = fn (string $css): string => preg_replace('/::(?=(?:before|after|first-line|first-letter)\b)/', ':', $css);
        $built = $short($built);
        $missing = array_filter(array_unique($m[0]), fn (string $selector): bool => !str_contains($built, $short($selector)));
        $this->assertSame([], array_values($missing), 'These styles are not in the build: run npm run build and commit public_html/build');
    }
}
