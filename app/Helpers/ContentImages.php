<?php

namespace App\Helpers;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Puts copies of a fitting size in place of the site's own photos in the text of news and articles. */
class ContentImages
{
    private const IMG = '/<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/iu';

    /** From the tag's start, over whole quoted values, so that a "src=" inside an alt isn't taken for the attribute. */
    private const SRC = '/^<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*?\s\Ksrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/iu';

    /** Only the img tags change: a link around a photo still opens the original. */
    public static function shrink(string $html): string
    {
        // null: text that isn't valid UTF-8
        return preg_replace_callback(self::IMG, fn (array $tag): string => self::tag($tag[0]), $html) ?? $html;
    }

    /** @return string[] the paths on the public disk of the photos in the text */
    public static function paths(string $html): array
    {
        preg_match_all(self::IMG, $html, $tags);

        return array_values(array_unique(array_filter(array_map(
            fn (string $tag): ?string => preg_match(self::SRC, $tag, $src) ? self::path($src) : null,
            $tags[0] ?? [], // text that isn't valid UTF-8 has none
        ))));
    }

    private static function tag(string $tag): string
    {
        if (!preg_match(self::SRC, $tag, $src) || ($path = self::path($src)) === null || preg_match('/\ssrcset\s*=/i', $tag)) {
            return $tag;
        }

        $copy = Thumbnail::path($path, Thumbnail::MAIN);
        if ($copy === $path) {
            return $tag;
        }
        $attributes = ['src' => Storage::disk('public')->url($copy)];
        // With a srcset a photo gets as wide as `sizes` says, which would stretch one that is narrower than the text.
        if (Thumbnail::width($copy) === Thumbnail::MAIN) {
            $attributes += Thumbnail::mainAttributes($path);
        }

        $new = implode(' ', array_map(
            fn (string $name, string $value): string => $name . '="' . e($value) . '"',
            array_keys($attributes),
            $attributes,
        ));

        return preg_replace_callback(self::SRC, fn (): string => $new, $tag, 1);
    }

    /** The photo's path on the public disk; null for other sites' images. */
    private static function path(array $src): ?string
    {
        $url = html_entity_decode($src[2] ?? $src[1], ENT_QUOTES | ENT_HTML5);
        $url = Str::before(Str::chopStart($url, rtrim((string) config('app.url'), '/')), '?');
        if (!str_starts_with($url, '/storage/')) {
            return null;
        }
        $path = rawurldecode(Str::after($url, '/storage/'));

        return str_contains($path, '..') || str_starts_with($path, Thumbnail::DIRECTORY . '/') ? null : $path;
    }
}
