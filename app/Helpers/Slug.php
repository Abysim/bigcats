<?php

namespace App\Helpers;

use Illuminate\Support\Str;

/** The address of news and articles that come through the API, from their title. */
class Slug
{
    /** The column holds 255: some room for a number after it. Letters like "щ" take several in the address. */
    private const LENGTH = 240;

    public static function fromTitle(string $title): string
    {
        $slug = rtrim(substr(Str::slug($title, language: config('app.locale')), 0, self::LENGTH), '-');

        // A title without letters or digits.
        return $slug === '' ? 'n-' . substr(md5($title), 0, 10) : $slug;
    }
}
