<?php

namespace Tests\Feature;

use App\Filament\App\Resources\NewsResource\Pages\ListNews;
use App\Filament\App\Resources\TagResource\Pages\ListTags;
use App\Filament\App\Resources\TagResource\Pages\Tags;
use App\Filament\App\Resources\TagResource\Widgets\TagCloud;
use App\Models\News;
use App\Models\Tag;
use App\Models\TagType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use ReflectionProperty;
use Tests\TestCase;

/** A tag that is only on unpublished news isn't shown to visitors, and unpublished news don't count for the others. */
class HiddenTagsTest extends TestCase
{
    use RefreshDatabase;

    private TagType $type;

    protected function setUp(): void
    {
        parent::setUp();

        // HasCustomSEO registers its hook once per class in a static flag, which outlives a test.
        foreach ([ListNews::class, ListTags::class, Tags::class] as $page) {
            (new ReflectionProperty($page, 'hasRegistredSEO'))->setValue(null, false);
        }

        $this->type = TagType::factory()->create();
        $this->tag('lion', 'лев', published: 5, unpublished: 1);
        $this->tag('tiger', 'тигр', published: 1, unpublished: 9);
        $this->tag('secret', 'прихований', published: 0, unpublished: 6);
        $this->tag('empty', 'порожній', published: 0, unpublished: 0);
    }

    public function test_the_tags_page_shows_the_same_tags_in_the_cloud_and_in_the_description(): void
    {
        $html = $this->get('/tags')->assertOk()
            ->assertSee('/tags/lion"', false)
            ->assertSee('/tags/tiger"', false)
            ->assertDontSee('прихований')
            ->assertDontSee('/tags/secret')
            ->assertDontSee('порожній')
            ->getContent();

        $this->assertStringContainsString('<meta name="description" content="Теґи: лев, тигр.">', $html);
    }

    public function test_the_cloud_under_a_list_of_news(): void
    {
        $this->get('/news')->assertOk()->assertSee('/tags/lion"', false)->assertDontSee('прихований')->assertDontSee('/tags/secret');
    }

    public function test_the_cloud_under_the_news_of_a_tag(): void
    {
        $this->get('/tags/lion')->assertOk()->assertSee('/tags/tiger"', false)->assertDontSee('прихований')->assertDontSee('/tags/secret');
    }

    public function test_the_sizes_go_by_the_published_news(): void
    {
        $sizes = array_column((new TagCloud)->getTags(), 'weight', 'name');

        $this->assertSame(['лев' => 40, 'тигр' => 10], $sizes);
    }

    public function test_the_sitemap_has_the_tags_with_more_than_four_published_news(): void
    {
        $dir = storage_path('framework/testing/hidden-tags-public');
        File::ensureDirectoryExists($dir);
        $this->app->usePublicPath($dir);

        try {
            $this->artisan('sitemap:generate')->assertSuccessful();
            $xml = (string) file_get_contents("$dir/sitemap.xml");
        } finally {
            File::deleteDirectory($dir);
        }

        $this->assertStringContainsString('/tags/lion<', $xml);
        $this->assertStringNotContainsString('/tags/tiger<', $xml); // its page has one, and noindex
        $this->assertStringNotContainsString('/tags/secret<', $xml);
    }

    /** By its address it opens as the page of any tag without news does: an empty list, closed to search engines. */
    public function test_the_page_of_a_hidden_tag_shows_no_news(): void
    {
        $this->get('/tags/secret')->assertOk()
            ->assertSee('<meta name="robots" content="noindex', false)
            ->assertSee('<meta name="description" content="' . config('seo.description.fallback') . '">', false)
            ->assertDontSee('Новина прихований')
            ->assertDontSee('href="' . url('/tags/secret') . '" style', false);
    }

    private function tag(string $slug, string $name, int $published, int $unpublished): void
    {
        $tag = Tag::factory()->create(['type_id' => $this->type->id, 'slug' => $slug, 'name' => $name, 'parent_id' => null]);
        foreach ([1 => $published, 0 => $unpublished] as $isPublished => $count) {
            for ($i = 0; $i < $count; $i++) {
                News::withoutEvents(fn () => News::factory()->create([
                    'title' => "Новина $name $isPublished $i",
                    'slug' => "$slug-$isPublished-$i",
                    'date' => '2026-12-01',
                    'content' => '<p>Текст</p>',
                    'source_url' => 'https://example.com/a',
                    'is_published' => (bool) $isPublished,
                    'is_original' => true,
                ]))->tags()->attach($tag);
            }
        }
    }
}
