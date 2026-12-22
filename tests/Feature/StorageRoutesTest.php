<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * No disk serves or accepts files through signed URLs (Laravel registers those routes for a local disk with 'serve').
 */
class StorageRoutesTest extends TestCase
{
    public function test_no_signed_storage_routes_are_registered(): void
    {
        $routes = array_filter(
            array_keys(Route::getRoutes()->getRoutesByName()),
            fn (string $name): bool => str_starts_with($name, 'storage.')
        );

        $this->assertSame([], array_values($routes));
    }

    public function test_a_file_cannot_be_put_to_storage(): void
    {
        Storage::fake('local');

        $this->call('PUT', '/storage/probe.txt', content: 'x')->assertStatus(405);

        Storage::disk('local')->assertMissing('probe.txt');
    }
}
