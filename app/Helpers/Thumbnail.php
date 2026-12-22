<?php

namespace App\Helpers;

use GdImage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Small copies of the public disk's images, for places that show them small. A copy is made on the first request for
 * it and named after the original's path, time and size, so a changed original gets a new one. They can be deleted at
 * any time.
 */
class Thumbnail
{
    public const DIRECTORY = 'thumbnails';

    /** Sharp up to 480 px on a double-density screen. */
    public const WIDTH = 960;

    private const QUALITY = 80;

    private const MAX_PIXELS = 13_000_000;

    /** Left for the rest of the page. */
    private const SPARE_MEMORY = 12 * 1024 * 1024;

    /** The path of the image's small copy on the public disk, or the image's own path when there can't be one. */
    public static function path(?string $path): ?string
    {
        $disk = Storage::disk('public');
        if (blank($path) || !$disk->exists($path)) {
            return $path;
        }

        $source = $disk->path($path);
        $key = md5(implode('|', [$path, filemtime($source), filesize($source), self::WIDTH, self::QUALITY]));
        $target = self::DIRECTORY . "/$key.jpg";
        if ($disk->exists($target)) {
            return $target;
        }

        $mark = "thumbnail-tried:$key";
        try {
            // Marked before the attempt, so that a crash (memory, a time limit) can't come back on every visit. The mark
            // stays for a day when there is no copy, also when the original is small enough. Visitors who come while
            // the copy is being made get the original.
            if (!Cache::add($mark, true, now()->addDay()) || !self::make($disk, $source, $target)) {
                return $path;
            }
            Cache::forget($mark);

            return $target;
        } catch (Throwable $e) {
            report(new RuntimeException("No thumbnail for $path: {$e->getMessage()}", previous: $e));

            return $path;
        }
    }

    /** False if the original is small enough already. */
    private static function make(Filesystem $disk, string $source, string $target): bool
    {
        [$width, $height, $type] = getimagesize($source) ?: throw new RuntimeException('not an image');

        // Browsers turn a photo by its EXIF orientation, which the copy doesn't keep.
        $angle = $type === IMAGETYPE_JPEG ? self::angle($source) : 0;
        $turned = $angle === 90 || $angle === 270;
        $scale = self::WIDTH / ($turned ? $height : $width);
        if ($scale >= 1) {
            return false;
        }
        $copyWidth = max(1, (int) round($width * $scale));
        $copyHeight = max(1, (int) round($height * $scale));

        if ($width * $height > self::MAX_PIXELS) {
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
