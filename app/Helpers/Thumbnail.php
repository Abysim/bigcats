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

    /** GD holds the whole picture in memory, about 5 bytes a pixel. */
    private const MAX_PIXELS = 13_000_000;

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
        if (Cache::has("thumbnail-failed:$key")) {
            return $path;
        }

        try {
            return self::make($disk, $source, $target) ? $target : $path;
        } catch (Throwable $e) {
            // Try again tomorrow, not on every visit.
            Cache::put("thumbnail-failed:$key", true, now()->addDay());
            report(new RuntimeException("No thumbnail for $path: {$e->getMessage()}", previous: $e));

            return $path;
        }
    }

    /** False if the original is small enough already. */
    private static function make(Filesystem $disk, string $source, string $target): bool
    {
        [$width, $height, $type] = getimagesize($source) ?: throw new RuntimeException('not an image');
        if ($width <= self::WIDTH) {
            return false;
        }
        if ($width * $height > self::MAX_PIXELS) {
            throw new RuntimeException("$width x $height is too large");
        }

        $image = self::read($source, $type);
        $width = min(self::WIDTH, imagesx($image));
        $height = max(1, (int) round(imagesy($image) * $width / imagesx($image)));
        $copy = imagecreatetruecolor($width, $height);
        imagefill($copy, 0, 0, imagecolorallocate($copy, 255, 255, 255)); // JPEG has no transparency
        imagecopyresampled($copy, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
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

    private static function read(string $source, int $type): GdImage
    {
        $image = match ($type) {
            IMAGETYPE_JPEG => imagecreatefromjpeg($source),
            IMAGETYPE_PNG => imagecreatefrompng($source),
            IMAGETYPE_WEBP => imagecreatefromwebp($source),
            IMAGETYPE_GIF => imagecreatefromgif($source),
            default => false,
        } ?: throw new RuntimeException('unreadable or an unsupported type');

        // Browsers turn a photo by its EXIF orientation, which the copy doesn't keep.
        $orientation = $type === IMAGETYPE_JPEG && function_exists('exif_read_data')
            ? (@exif_read_data($source)['Orientation'] ?? 1)
            : 1;
        $angle = [3 => 180, 6 => 270, 8 => 90][$orientation] ?? 0;

        return $angle ? imagerotate($image, $angle, 0) : $image;
    }
}
