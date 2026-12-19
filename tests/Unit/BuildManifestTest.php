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
}
