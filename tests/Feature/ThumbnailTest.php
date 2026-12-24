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
            $this->disk->put("articles/a.$extension", $this->heavy($this->bytes(fn ($stream) => $save($image, $stream))));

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

    public function test_a_turned_photo_that_shows_narrow_keeps_its_width(): void
    {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('No exif extension.');
        }
        $this->putWithOrientation('articles/narrow.jpg', imagecreatetruecolor(1200, 900), 6);

        $this->assertSame([900, 1200], $this->dimensions(Thumbnail::path('articles/narrow.jpg')));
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

    public function test_a_png_is_decoded_into_memory_of_its_own(): void
    {
        Exceptions::fake();
        $this->disk->put('articles/big.png', $this->heavy($this->bytes(fn ($stream) => imagepng(imagecreatetruecolor(3000, 2000), $stream))));

        // The open picture and its copy take 26 MB, the buffer 23 MB, and 12 MB stay free.
        $path = $this->withFreeMemory(50, fn () => Thumbnail::path('articles/big.png'));

        $this->assertSame('articles/big.png', $path);
        Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'not enough memory'));
    }

    public function test_the_page_opens_when_the_cache_does_not_work(): void
    {
        Exceptions::fake();
        $this->disk->put('articles/lion.jpg', $this->image(2048, 1365));
        Cache::shouldReceive('add')->andThrow(new RuntimeException('no database'));

        $this->assertSame('articles/lion.jpg', Thumbnail::path('articles/lion.jpg'));
        Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'no database'));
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
        $this->disk->put('articles/small.jpg', $this->bytes(fn ($stream) => imagejpeg(imagecreatetruecolor(900, 600), $stream)));

        $this->assertNull(Thumbnail::path(null));
        $this->assertSame('articles/missing.jpg', Thumbnail::path('articles/missing.jpg'));
        $this->assertSame('articles/small.jpg', Thumbnail::path('articles/small.jpg'));
        Exceptions::assertNothingReported();

        // A broken file is reported once, not on every visit.
        $this->disk->put('articles/broken.jpg', $this->heavy(substr($this->image(2048, 1365), 0, 200)));
        $this->disk->put('articles/text.jpg', 'not an image');
        foreach (['articles/broken.jpg', 'articles/broken.jpg', 'articles/text.jpg', 'articles/text.jpg'] as $path) {
            $this->assertSame($path, Thumbnail::path($path));
        }
        Exceptions::assertReportedCount(2);
        $this->assertSame([], $this->disk->allFiles(Thumbnail::DIRECTORY));
    }

    public function test_each_place_gets_its_width(): void
    {
        $this->disk->put('news/a.jpg', $this->image(2048, 1365));

        foreach ([Thumbnail::LIST => 480, Thumbnail::WIDGET => 640, Thumbnail::CARD => 960, Thumbnail::MAIN => 1200, Thumbnail::LARGE => 1600] as $width => $expected) {
            $this->assertSame($expected, $this->dimensions(Thumbnail::path('news/a.jpg', $width))[0]);
        }
        $this->assertCount(5, $this->disk->allFiles(Thumbnail::DIRECTORY));
    }

    public function test_an_image_is_copied_for_its_weight_not_only_for_its_width(): void
    {
        $plain = $this->bytes(fn ($stream) => imagejpeg(imagecreatetruecolor(1300, 800), $stream));
        $this->disk->put('news/light.jpg', $plain); // wider than the copy, but there is nothing to save
        $this->disk->put('news/heavy.png', $this->heavy($this->bytes(fn ($stream) => imagepng(imagecreatetruecolor(700, 500), $stream))));

        $this->assertSame('news/light.jpg', Thumbnail::path('news/light.jpg', Thumbnail::MAIN));
        $this->assertSame([700, 500], $this->dimensions(Thumbnail::path('news/heavy.png', Thumbnail::MAIN)));
    }

    public function test_a_copy_that_saves_nothing_is_not_kept(): void
    {
        Exceptions::fake();
        // Noise at a low quality: over the light weight for its size, and a copy of a better quality is heavier still.
        mt_srand(1);
        $image = imagecreatetruecolor(400, 300);
        for ($x = 0; $x < 400; $x++) {
            for ($y = 0; $y < 300; $y++) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        $this->disk->put('news/noise.jpg', $this->bytes(fn ($stream) => imagejpeg($image, $stream, 30)));
        $this->assertGreaterThan(400 * 300 / 4, $this->disk->size('news/noise.jpg'));

        $this->assertSame('news/noise.jpg', Thumbnail::path('news/noise.jpg'));
        $this->assertSame([], $this->disk->allFiles(Thumbnail::DIRECTORY));
        Exceptions::assertNothingReported();
    }

    public function test_a_gif_stays_as_it_may_be_animated_but_a_preview_is_a_jpeg(): void
    {
        $gif = $this->heavy($this->bytes(fn ($stream) => imagegif(imagecreatetruecolor(1400, 800), $stream)));
        $this->disk->put('news/a.gif', $gif);
        $webp = $this->bytes(fn ($stream) => imagewebp(imagecreatetruecolor(800, 500), $stream));
        $this->disk->put('news/light.webp', $webp);
        $this->disk->put('news/light.jpg', $this->bytes(fn ($stream) => imagejpeg(imagecreatetruecolor(800, 500), $stream)));

        $this->assertSame('news/a.gif', Thumbnail::path('news/a.gif', Thumbnail::MAIN));
        $this->assertSame('news/light.webp', Thumbnail::path('news/light.webp', Thumbnail::MAIN));

        foreach (['news/a.gif' => [1200, 686], 'news/light.webp' => [800, 500]] as $path => $dimensions) {
            $preview = Thumbnail::preview($path);
            $this->assertSame($dimensions, $this->dimensions($preview));
            $this->assertSame(IMAGETYPE_JPEG, getimagesize($this->disk->path($preview))[2]);
        }
        $this->assertSame('news/light.jpg', Thumbnail::preview('news/light.jpg'));
        // The page itself keeps the lighter WebP, though there is a copy now.
        $this->assertSame('news/light.webp', Thumbnail::path('news/light.webp', Thumbnail::MAIN));
    }

    public function test_a_main_photo_offers_its_copies_and_a_smaller_original_as_the_largest(): void
    {
        $this->disk->put('news/a.jpg', $this->image(2048, 1365));
        // Light for 1200 px and more, heavy for 640 px. The name would break a srcset.
        $light = str_pad($this->bytes(fn ($stream) => imagejpeg(imagecreatetruecolor(1280, 853), $stream)), 150_000, "\0");
        $this->disk->put('news/Фото, 1 [1].jpg', $light);
        $this->disk->put('news/small.jpg', $this->bytes(fn ($stream) => imagejpeg(imagecreatetruecolor(500, 300), $stream)));

        $attributes = Thumbnail::mainAttributes('news/a.jpg');
        $this->assertSame(Thumbnail::MAIN_SIZES, $attributes['sizes']);
        $this->assertMatchesRegularExpression('#^\S+/thumbnails/\w+\.jpg 640w, \S+/thumbnails/\w+\.jpg 1200w, \S+/thumbnails/\w+\.jpg 1600w$#', $attributes['srcset']);
        $this->assertMatchesRegularExpression(
            '#^\S+/thumbnails/\w+\.jpg 640w, \S+/news/%D0%A4%D0%BE%D1%82%D0%BE%2C%201%20%5B1%5D\.jpg 1280w$#',
            Thumbnail::mainAttributes('news/Фото, 1 [1].jpg')['srcset'],
        );
        $this->disk->put('news/narrow.png', $this->heavy($this->bytes(fn ($stream) => imagepng(imagecreatetruecolor(800, 500), $stream))));
        $copies = count($this->disk->allFiles(Thumbnail::DIRECTORY));
        $this->assertStringEndsWith(' 800w', Thumbnail::mainAttributes('news/narrow.png')['srcset']);
        $this->assertCount($copies + 2, $this->disk->allFiles(Thumbnail::DIRECTORY)); // no second copy 800 px wide

        foreach (['news/small.jpg', 'news/missing.jpg', null] as $path) {
            $this->assertSame([], Thumbnail::mainAttributes($path));
        }
    }

    public function test_a_page_stops_making_copies_after_a_while(): void
    {
        $this->disk->put('news/a.jpg', $this->image(2048, 1365));
        $this->disk->put('news/b.jpg', $this->image(2048, 1365) . '.');
        $copy = Thumbnail::path('news/a.jpg');
        $this->app->instance(Thumbnail::class . '.seconds', 60.0);

        $this->assertSame($copy, Thumbnail::path('news/a.jpg'));
        $this->assertSame('news/b.jpg', Thumbnail::path('news/b.jpg'));
        // The command goes on, and the next request too.
        $this->assertStringStartsWith('thumbnails/', Thumbnail::unhurried(fn () => Thumbnail::path('news/b.jpg', Thumbnail::LIST)));
        $this->app->forgetInstance(Thumbnail::class . '.seconds');
        $this->assertStringStartsWith('thumbnails/', Thumbnail::path('news/b.jpg'));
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
        $this->disk->put($path, $this->heavy(substr($jpeg, 0, 2) . $segment . substr($jpeg, 2)));
    }

    /** The tests' pictures are too plain to weigh much. Zeros after the end don't disturb what reads the image. */
    private function heavy(string $image): string
    {
        return str_pad($image, 2 * 1024 * 1024, "\0");
    }

    /** A picture that is heavy for its size. */
    private function image(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        for ($i = 0; $i < 200; $i++) {
            imagefilledellipse($image, ($i * 97) % $width, ($i * 61) % $height, 200, 200, ($i * 7919 * 4093) & 0xFFFFFF);
        }

        return $this->heavy($this->bytes(fn ($stream) => imagejpeg($image, $stream, 90)));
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
