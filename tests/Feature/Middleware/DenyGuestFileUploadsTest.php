<?php

namespace Tests\Feature\Middleware;

use App\Http\Middleware\DenyGuestFileUploads;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\GenerateSignedUploadUrl;
use Tests\TestCase;

class DenyGuestFileUploadsTest extends TestCase
{
    private const DISK = 'tmp-for-tests';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(self::DISK);
    }

    private function upload(): \Illuminate\Testing\TestResponse
    {
        return $this->post((new GenerateSignedUploadUrl)->forLocal(), [
            'files' => [UploadedFile::fake()->create('photo.jpg', 10, 'image/jpeg')],
        ], ['Accept' => 'application/json']);
    }

    private function storedFiles(): array
    {
        return Storage::disk(self::DISK)->allFiles(FileUploadConfiguration::path());
    }

    public function test_upload_route_uses_the_guard_and_keeps_the_throttle(): void
    {
        $middleware = Route::getRoutes()->getByName('livewire.upload-file')->gatherMiddleware();

        $this->assertContains(DenyGuestFileUploads::class, $middleware);
        $this->assertContains('throttle:60,1', $middleware);
        $this->assertContains('web', $middleware);
    }

    public function test_guest_cannot_upload_even_with_a_valid_signed_url(): void
    {
        $this->upload()->assertForbidden();

        $this->assertSame([], $this->storedFiles());
    }

    public function test_signed_in_user_can_upload(): void
    {
        $this->actingAs(User::factory()->make(['id' => 1]));

        $this->upload()->assertOk()->assertJsonCount(1, 'paths');

        $this->assertCount(1, $this->storedFiles());
    }

    public function test_signed_in_user_still_needs_a_valid_signature(): void
    {
        $this->actingAs(User::factory()->make(['id' => 1]));

        $this->post(route('livewire.upload-file'), [
            'files' => [UploadedFile::fake()->create('photo.jpg', 10, 'image/jpeg')],
        ], ['Accept' => 'application/json'])->assertUnauthorized();

        $this->assertSame([], $this->storedFiles());
    }
}
