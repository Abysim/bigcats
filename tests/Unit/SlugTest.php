<?php

namespace Tests\Unit;

use App\Helpers\Slug;
use Illuminate\Support\Str;
use Tests\TestCase;

class SlugTest extends TestCase
{
    public function test_an_ordinary_title(): void
    {
        $title = 'Леви біля річки: 12 фото';

        $this->assertSame(Str::slug($title, language: config('app.locale')), Slug::fromTitle($title));
    }

    public function test_a_title_without_letters_or_digits(): void
    {
        $this->assertMatchesRegularExpression('/^n-[0-9a-f]{10}$/', Slug::fromTitle('!!!'));
        $this->assertSame(Slug::fromTitle('!!!'), Slug::fromTitle('!!!'));
        $this->assertNotSame(Slug::fromTitle('!!!'), Slug::fromTitle('???'));
    }

    public function test_a_long_title(): void
    {
        $slug = Slug::fromTitle(str_repeat('а', 239) . ' ще слова');

        $this->assertSame(str_repeat('a', 239), $slug);
        $this->assertSame(240, strlen(Slug::fromTitle(str_repeat('щ', 255))));
    }
}
