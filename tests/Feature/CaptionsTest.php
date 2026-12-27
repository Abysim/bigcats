<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\News;
use App\Models\Photo;
use App\Models\Tag;
use App\Models\TagType;
use App\Models\User;
use DOMDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The photos' alt and title hold the text as it was written, whatever signs it has. */
class CaptionsTest extends TestCase
{
    use RefreshDatabase;

    private const CAPTION = 'Лев "Симба" & <i>друзі</i> \'біля\' \\ річки';

    private const TITLE = 'Про "левів" & <i>тигрів</i>';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::disk('public')->put('news/a.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $photo = ['image' => 'news/a.png', 'image_caption' => self::CAPTION, 'title' => self::TITLE, 'is_published' => true];

        $home = Article::factory()->create(['parent_id' => null, 'slug' => 'home'] + $photo);
        Article::factory()->create(['parent_id' => $home->id, 'slug' => 'lion', 'is_featured' => true] + $photo);
        $tag = Tag::factory()->create([
            'type_id' => TagType::factory()->create(['name' => TagType::SPECIES])->id, 'slug' => 'lion', 'name' => 'лев', 'parent_id' => null,
        ]);
        News::withoutEvents(fn (): News => News::factory()->create([
            'slug' => 'news-1', 'date' => '2026-12-01', 'source_url' => 'https://example.com/a', 'is_original' => true,
        ] + $photo))->tags()->attach($tag);
    }

    public function test_on_the_public_pages(): void
    {
        $this->assertContains([self::TITLE, self::CAPTION], $this->photos('/'), 'the card of an article');
        foreach (['/', '/lion', '/news', '/news/2026/12/01/news-1', '/tags/lion'] as $address) {
            $this->assertContains(self::CAPTION, array_column($this->photos($address), 0), $address);
        }
    }

    public function test_in_the_admin_panel(): void
    {
        $this->actingAs(User::factory()->create(['id' => 1]));

        Photo::factory()->create(['name' => self::CAPTION]);

        foreach (['/admin/news', '/admin/articles', '/admin/photos'] as $address) {
            $this->assertContains([self::CAPTION, self::CAPTION], $this->photos($address), $address);
        }
    }

    /** @return array<array{string, string}> the alt and title of each photo on the page */
    private function photos(string $address): array
    {
        $html = $this->get($address)->assertOk()->getContent();
        $this->assertStringNotContainsString('<i>', $html, $address);

        $page = new DOMDocument;
        @$page->loadHTML('<?xml encoding="utf-8"?>' . $html);

        return array_map(
            fn ($img): array => [$img->getAttribute('alt'), $img->getAttribute('title')],
            iterator_to_array($page->getElementsByTagName('img'), false),
        );
    }
}
