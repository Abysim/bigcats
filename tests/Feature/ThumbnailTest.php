<?php

namespace Tests\Feature;

use App\Helpers\Thumbnail;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ThumbnailTest extends TestCase
{
    private FilesystemAdapter $disk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = Storage::fake('public');
    }

    public function test_a_large_image_gets_a_small_copy_once(): void
    {
        $this->disk->put('articles/lion.jpg', $this->image(2048, 1365));

        $path = Thumbnail::path('articles/lion.jpg');

        $this->assertStringStartsWith('thumbnails/', $path);
        $this->assertSame([960, 640], $this->dimensions($path));
        $this->assertLessThan($this->disk->size('articles/lion.jpg'), $this->disk->size($path));

        $this->disk->put($path, 'made before');
        $this->assertSame($path, Thumbnail::path('articles/lion.jpg'));
        $this->assertSame('made before', $this->disk->get($path));
        $this->assertCount(1, $this->disk->allFiles(Thumbnail::DIRECTORY));
    }

    public function test_a_changed_image_gets_a_new_copy(): void
    {
        $this->disk->put('articles/lion.jpg', $this->image(2048, 1365));
        $before = Thumbnail::path('articles/lion.jpg');

        $this->disk->put('articles/lion.jpg', $this->image(1500, 1500));
        touch($this->disk->path('articles/lion.jpg'), time() + 60);
        clearstatcache();
        $after = Thumbnail::path('articles/lion.jpg');

        $this->assertNotSame($before, $after);
        $this->assertSame([960, 960], $this->dimensions($after));
    }

    public function test_png_and_webp_get_a_jpeg_copy_on_white(): void
    {
        foreach (['png' => 'imagepng', 'webp' => 'imagewebp'] as $extension => $save) {
            $image = imagecreatetruecolor(1920, 1080);
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
            $this->disk->put("articles/a.$extension", $this->bytes(fn ($stream) => $save($image, $stream)));

            $path = Thumbnail::path("articles/a.$extension");

            $this->assertSame([960, 540], $this->dimensions($path));
            $color = imagecolorat(imagecreatefromjpeg($this->disk->path($path)), 100, 100);
            $this->assertSame(0xFFFFFF, $color);
        }
    }

    public function test_a_photo_is_turned_as_its_exif_says(): void
    {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('No exif extension.');
        }
        // An APP1 segment with one tag, orientation 6 (turn clockwise), right after the JPEG's start marker.
        $tiff = "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, 6, 0) . pack('V', 0);
        $segment = "\xFF\xE1" . pack('n', strlen($tiff) + 8) . "Exif\0\0" . $tiff;
        $jpeg = $this->image(2000, 1000);
        $this->disk->put('articles/phone.jpg', substr($jpeg, 0, 2) . $segment . substr($jpeg, 2));

        $this->assertSame([960, 1920], $this->dimensions(Thumbnail::path('articles/phone.jpg')));
    }

    public function test_the_original_stays_when_a_copy_is_not_needed_or_not_possible(): void
    {
        Exceptions::fake();
        $this->disk->put('articles/small.jpg', $this->image(900, 600));

        $this->assertNull(Thumbnail::path(null));
        $this->assertSame('articles/missing.jpg', Thumbnail::path('articles/missing.jpg'));
        $this->assertSame('articles/small.jpg', Thumbnail::path('articles/small.jpg'));
        Exceptions::assertNothingReported();

        // A broken file is reported once, not on every visit.
        $this->disk->put('articles/broken.jpg', substr($this->image(2048, 1365), 0, 200));
        $this->disk->put('articles/text.jpg', 'not an image');
        foreach (['articles/broken.jpg', 'articles/broken.jpg', 'articles/text.jpg', 'articles/text.jpg'] as $path) {
            $this->assertSame($path, Thumbnail::path($path));
        }
        Exceptions::assertReportedCount(2);
        $this->assertSame([], $this->disk->allFiles(Thumbnail::DIRECTORY));
    }

    private function image(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        for ($i = 0; $i < 200; $i++) {
            imagefilledellipse($image, ($i * 97) % $width, ($i * 61) % $height, 200, 200, ($i * 7919 * 4093) & 0xFFFFFF);
        }

        return $this->bytes(fn ($stream) => imagejpeg($image, $stream, 90));
    }

    private function bytes(callable $save): string
    {
        $stream = fopen('php://temp', 'r+b');
        $save($stream);

        return stream_get_contents($stream, offset: 0);
    }

    private function dimensions(string $path): array
    {
        return array_slice(getimagesize($this->disk->path($path)), 0, 2);
    }
}
