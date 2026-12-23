<?php

namespace Tests\Feature;

use App\Helpers\Thumbnail;
use GdImage;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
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

    #[DataProvider('orientations')]
    public function test_a_photo_is_turned_as_its_exif_says(int $orientation, array $dimensions, array $redCorner): void
    {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('No exif extension.');
        }
        $image = imagecreatetruecolor(2000, 1000);
        imagefilledrectangle($image, 0, 0, 999, 499, 0xFF0000); // the stored top left quarter is red
        $this->putWithOrientation('articles/phone.jpg', $image, $orientation);

        $path = Thumbnail::path('articles/phone.jpg');

        $this->assertSame($dimensions, $this->dimensions($path));
        $copy = imagecreatefromjpeg($this->disk->path($path));
        foreach ([[0.1, 0.1], [0.9, 0.1], [0.1, 0.9], [0.9, 0.9]] as $corner) {
            $color = imagecolorat($copy, (int) ($corner[0] * $dimensions[0]), (int) ($corner[1] * $dimensions[1]));
            $this->assertSame($corner === $redCorner, ($color >> 16) > 128, implode(' ', $corner));
        }
    }

    public static function orientations(): array
    {
        return [
            'as stored' => [1, [960, 480], [0.1, 0.1]],
            'upside down' => [3, [960, 480], [0.9, 0.9]],
            'clockwise' => [6, [960, 1920], [0.9, 0.1]],
            'counterclockwise' => [8, [960, 1920], [0.1, 0.9]],
        ];
    }

    public function test_a_turned_photo_that_shows_narrow_is_left_as_it_is(): void
    {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('No exif extension.');
        }
        $this->putWithOrientation('articles/narrow.jpg', imagecreatetruecolor(1200, 900), 6);

        $this->assertSame('articles/narrow.jpg', Thumbnail::path('articles/narrow.jpg'));
    }

    public function test_a_large_photo_that_may_not_fit_in_memory_is_not_opened(): void
    {
        Exceptions::fake();
        $this->putWithOrientation('articles/phone.jpg', imagecreatetruecolor(4160, 3120), 6);

        // The open photo and its copy take 68 MB, and 12 MB stay free. By 4 bytes a pixel it would seem to fit.
        $path = $this->withFreeMemory(73, fn () => Thumbnail::path('articles/phone.jpg'));

        $this->assertSame('articles/phone.jpg', $path);
        Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'not enough memory'));

        // The next day, with the tests' own limit (phpunit.xml).
        $this->travel(25)->hours();
        $this->assertStringStartsWith('thumbnails/', Thumbnail::path('articles/phone.jpg'));
    }

    public function test_a_webp_file_counts_towards_the_memory(): void
    {
        Exceptions::fake();
        $this->disk->put('articles/big.webp', $this->bytes(fn ($stream) => imagewebp(imagecreatetruecolor(2000, 1500), $stream)));
        $file = fopen($this->disk->path('articles/big.webp'), 'r+b');
        ftruncate($file, 20 * 1024 * 1024);
        fclose($file);

        // The open picture and its copy take 15 MB, the file 20 MB, and 12 MB stay free.
        $path = $this->withFreeMemory(40, fn () => Thumbnail::path('articles/big.webp'));

        $this->assertSame('articles/big.webp', $path);
        Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'not enough memory'));
    }

    public function test_an_attempt_is_marked_until_it_succeeds(): void
    {
        $this->disk->put('articles/lion.jpg', $this->image(2048, 1365));
        $marks = [];
        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$marks) {
            // The mark is there before the copy: a crash from here on leaves it, and a visitor in the meantime gets the
            // original.
            $marks[] = [$event->key, $this->disk->allFiles(Thumbnail::DIRECTORY), Thumbnail::path('articles/lion.jpg')];
        });

        $path = Thumbnail::path('articles/lion.jpg');

        $this->assertStringStartsWith('thumbnails/', $path);
        $this->assertCount(1, $marks);
        $this->assertSame([[], 'articles/lion.jpg'], array_slice($marks[0], 1));
        $this->assertFalse(Cache::has($marks[0][0]));
        $this->disk->delete($path);
        $this->assertSame($path, Thumbnail::path('articles/lion.jpg'));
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

    /** Runs the callback with a memory_limit that leaves it that many MB. */
    private function withFreeMemory(int $megabytes, callable $callback): mixed
    {
        $limit = ini_get('memory_limit');
        gc_mem_caches();
        ini_set('memory_limit', (string) (memory_get_usage(true) + $megabytes * 1024 * 1024));
        try {
            return $callback();
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    /** Stores the image as a JPEG with an EXIF orientation, as phones do. */
    private function putWithOrientation(string $path, GdImage $image, int $orientation): void
    {
        // An APP1 segment with that one tag, right after the JPEG's start marker.
        $tiff = "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0);
        $segment = "\xFF\xE1" . pack('n', strlen($tiff) + 8) . "Exif\0\0" . $tiff;
        $jpeg = $this->bytes(fn ($stream) => imagejpeg($image, $stream, 90));
        $this->disk->put($path, substr($jpeg, 0, 2) . $segment . substr($jpeg, 2));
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
