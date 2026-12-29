<?php

namespace App\Helpers;

use GdImage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Copies of the public disk's images, each as large as the place that shows it needs. A copy is made on the first
 * request for it and named after the original's path, time and size, so a changed original gets a new one. They can be
 * deleted at any time; `php artisan thumbnails:make` makes them all beforehand. The originals are never changed.
 */
class Thumbnail
{
    public const DIRECTORY = 'thumbnails';

    // The widths, in the image's own pixels. The places' sizes on the page are in CSS pixels, and a phone or a good
    // monitor puts 2 or 3 of its own into each.

    /** The 160 x 120 picture of a news list. */
    public const LIST = 480;

    /** A picture of the news widget: 311 px in the right column, about 200 px on a phone. */
    public const WIDGET = 640;

    /** A card of a species article, 476 px, and the "Види" widget. */
    public const CARD = 960;

    /** A page's main photo, up to 1032 px, and the preview in social networks, which ask for 1200 px. */
    public const MAIN = 1200;

    /** The same main photo on a double-density monitor. */
    public const LARGE = 1600;

    /** How wide a page's main photo and the photos in its text are: resources/css/filament/app/theme.css, the grid. */
    public const MAIN_SIZES = '(min-width: 1536px) 1032px, (min-width: 1024px) calc(75vw - 120px), calc(100vw - 80px)';

    private const QUALITY = 80;

    /** An original with no more bytes than this for each pixel of the copy is light enough to be shown itself. */
    private const LIGHT_BYTES_PER_PIXEL = 0.25;

    private const MAX_PIXELS = 13_000_000;

    /** Left for the rest of the page. */
    private const SPARE_MEMORY = 12 * 1024 * 1024;

    /** A page with many new photos makes copies for this long; the rest are originals until the next visits. */
    private const SECONDS_PER_REQUEST = 1.0;

    private static bool $unhurried = false;

    /** The path of the image's copy on the public disk, or the image's own path when it needs none or can't have one. */
    public static function path(?string $path, int $width = self::CARD): ?string
    {
        return self::find($path, $width);
    }

    /**
     * The image for link previews in social networks and for feed readers: not every one of them takes WebP, so
     * anything but a JPEG or a PNG gets a JPEG copy, however light it is.
     */
    public static function preview(?string $path): ?string
    {
        return self::find($path, self::MAIN, [IMAGETYPE_JPEG, IMAGETYPE_PNG]);
    }

    /** The srcset of a page's main photo, with the original in place of the copies it doesn't need. */
    private static function srcset(?string $path): ?string
    {
        $disk = Storage::disk('public');
        if (!self::exists($path)) {
            return null;
        }

        $candidates = [];
        $originalWidth = self::width($path);
        foreach ([self::WIDGET, self::MAIN, self::LARGE] as $width) {
            $copy = self::path($path, $width);
            $candidates[$copy] ??= self::width($copy);
            if ($originalWidth <= $width) {
                break; // a larger copy would be the same one again
            }
        }
        if (count($candidates) < 2 || in_array(null, $candidates, true)) {
            return null;
        }

        return implode(', ', array_map(
            // A space or a comma in a file's name would end the address.
            fn (string $copy, int $width): string => $disk->url(implode('/', array_map('rawurlencode', explode('/', $copy)))) . " {$width}w",
            array_keys($candidates),
            $candidates,
        ));
    }

    /** The attributes that let a browser choose among a main photo's copies. */
    public static function mainAttributes(?string $path): array
    {
        $srcset = self::srcset($path);

        return $srcset === null ? [] : ['srcset' => $srcset, 'sizes' => self::MAIN_SIZES];
    }

    /** How wide the image shows; null if it can't be read. */
    public static function width(string $path): ?int
    {
        $source = Storage::disk('public')->path($path);
        [$width, $height, $type] = @getimagesize($source) ?: [null, null, null];

        return self::isTurned($source, $type) ? $height : $width;
    }

    /** Runs the callback without the limits that keep a visitor from waiting: for the command. */
    public static function unhurried(callable $callback): mixed
    {
        self::$unhurried = true;
        try {
            return $callback();
        } finally {
            self::$unhurried = false;
        }
    }

    /** @param int[]|null $formats the original's types that will do; null if any will */
    private static function find(?string $path, int $width, ?array $formats = null): ?string
    {
        if (!self::exists($path)) {
            return $path;
        }

        $start = null;
        try {
            $disk = Storage::disk('public');
            $source = $disk->path($path);
            // Before a look for a copy: there may be one that was made for a preview, and a GIF would stand still in it.
            if (self::isLight($source, $width, $formats)) {
                return $path;
            }
            $key = md5(implode('|', [$path, filemtime($source), filesize($source), $width, self::QUALITY]));
            $target = self::DIRECTORY . "/$key.jpg";
            if ($disk->exists($target)) {
                // A preview's JPEG can be heavier than the WebP it was made from.
                return $formats === null && filesize($disk->path($target)) > filesize($source) ? $path : $target;
            }
            if (!self::$unhurried && self::secondsSpent() > self::SECONDS_PER_REQUEST) {
                return $path;
            }

            $start = microtime(true);
            $mark = "thumbnail-tried:$key";
            // Marked before the attempt, so that a crash (memory, a time limit) can't come back on every visit. The mark
            // stays for a day when there is no copy. Visitors who come while the copy is being made get the original.
            $isFirst = Cache::add($mark, true, now()->addDay());
            if ((!$isFirst && !self::$unhurried) || !self::make($disk, $source, $target, $width, $formats)) {
                return $path;
            }
            Cache::forget($mark);

            return $target;
        } catch (Throwable $e) {
            // A line for each photo; the trace is the same for many of them, and only the first ones get into the log.
            Log::warning("No thumbnail for $path: {$e->getMessage()}");
            report($e);

            return $path;
        } finally {
            if ($start !== null) {
                app()->instance(self::class . '.seconds', self::secondsSpent() + microtime(true) - $start);
            }
        }
    }

    /** Kept in the container, so that it starts anew with each request and each test. */
    private static function secondsSpent(): float
    {
        return app()->bound(self::class . '.seconds') ? app(self::class . '.seconds') : 0.0;
    }

    /**
     * A plain look at the file. The disk's exists() throws on invisible characters, line breaks and broken UTF-8, which
     * an address in a text can hold, and also takes a folder or a path with backslashes for a file.
     */
    private static function exists(?string $path): bool
    {
        return filled($path) && is_file(Storage::disk('public')->path($path));
    }

    /** Whether the original can be shown itself: a copy that wide would save little. */
    private static function isLight(string $source, int $width, ?array $formats): bool
    {
        [$originalWidth, $originalHeight, $type] = @getimagesize($source) ?: [0, 0, null];
        if ($type === null || ($formats !== null && !in_array($type, $formats, true))) {
            return false; // what isn't an image goes on to be reported
        }
        if ($type === IMAGETYPE_GIF) {
            return true; // it may be animated, and a copy would stand still
        }
        [$shownWidth, $shownHeight] = self::isTurned($source, $type)
            ? [$originalHeight, $originalWidth]
            : [$originalWidth, $originalHeight];
        $scale = min(1, $width / $shownWidth);

        return filesize($source) <= $shownWidth * $scale * $shownHeight * $scale * self::LIGHT_BYTES_PER_PIXEL;
    }

    private static function isTurned(string $source, ?int $type): bool
    {
        return $type === IMAGETYPE_JPEG && in_array(self::angle($source), [90, 270], true);
    }

    /** False if the copy came out no smaller than an original that will do itself. */
    private static function make(Filesystem $disk, string $source, string $target, int $maxWidth, ?array $formats): bool
    {
        [$width, $height, $type] = getimagesize($source) ?: throw new RuntimeException('not an image');

        // Browsers turn a photo by its EXIF orientation, which the copy doesn't keep.
        $angle = $type === IMAGETYPE_JPEG ? self::angle($source) : 0;
        $turned = $angle === 90 || $angle === 270;
        $scale = min(1, $maxWidth / ($turned ? $height : $width));
        $copyWidth = max(1, (int) round($width * $scale));
        $copyHeight = max(1, (int) round($height * $scale));

        if ($width * $height > self::MAX_PIXELS && !self::$unhurried) {
            throw new RuntimeException("$width x $height is too large");
        }
        // The original and the copy are open together. A PNG is first decoded into a buffer of its own, and a WebP file
        // is read into memory whole.
        self::checkMemory(
            self::memoryFor($width, $height)
            + self::memoryFor($copyWidth, $copyHeight)
            + match ($type) {
                IMAGETYPE_PNG => $width * $height * 4,
                IMAGETYPE_WEBP => filesize($source),
                default => 0,
            }
        );

        $image = self::read($source, $type);
        $copy = imagecreatetruecolor($copyWidth, $copyHeight);
        // JPEG has no transparency. Not imagefill(), which needs as much memory again.
        imagefilledrectangle($copy, 0, 0, $copyWidth, $copyHeight, imagecolorallocate($copy, 255, 255, 255));
        imagecopyresampled($copy, $image, 0, 0, 0, 0, $copyWidth, $copyHeight, $width, $height);
        unset($image); // the original's memory, before the turn needs more
        if ($angle) {
            $copy = imagerotate($copy, $angle, 0);
        }
        imageinterlace($copy, true);

        $stream = fopen('php://temp', 'r+b');
        imagejpeg($copy, $stream, self::QUALITY);
        if (fstat($stream)['size'] >= filesize($source) && ($formats === null || in_array($type, $formats, true))) {
            return false;
        }
        rewind($stream);

        // Moved into place whole, so that no visitor gets a half-written file.
        $part = "$target." . Str::random(8);
        if (!$disk->put($part, $stream) || !$disk->move($part, $target)) {
            throw new RuntimeException("can't write $target");
        }

        return true;
    }

    /** What PHP takes for an open image: 4 bytes a pixel, each row in whole 4 KB pages. */
    private static function memoryFor(int $width, int $height): int
    {
        return $height * (int) ceil($width * 4 / 4096) * 4096;
    }

    /** Running out of memory ends the request and can't be caught, so an image that may not fit isn't opened. */
    private static function checkMemory(int $bytes): void
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        gc_mem_caches(); // what earlier images gave back still counts towards the limit until then
        if ($limit > 0 && memory_get_usage(true) + $bytes + self::SPARE_MEMORY > $limit) {
            throw new RuntimeException('not enough memory (memory_limit ' . ini_get('memory_limit') . ')');
        }
    }

    /** The turn the photo's EXIF asks for, in imagerotate()'s degrees (counterclockwise). */
    private static function angle(string $source): int
    {
        $orientation = function_exists('exif_read_data') ? (@exif_read_data($source)['Orientation'] ?? 1) : 1;

        return match ($orientation) {
            3 => 180,
            6 => 270,
            8 => 90,
            default => 0,
        };
    }

    private static function read(string $source, int $type): GdImage
    {
        return match ($type) {
            IMAGETYPE_JPEG => imagecreatefromjpeg($source),
            IMAGETYPE_PNG => imagecreatefrompng($source),
            IMAGETYPE_WEBP => imagecreatefromwebp($source),
            IMAGETYPE_GIF => imagecreatefromgif($source),
            default => false,
        } ?: throw new RuntimeException('unreadable or an unsupported type');
    }
}
