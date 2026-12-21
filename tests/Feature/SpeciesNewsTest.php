<?php

namespace Tests\Feature;

use App\Filament\App\Resources\NewsResource\Widgets\LatestNews;
use App\Models\Article;
use App\Models\News;
use App\Models\Tag;
use App\Models\TagType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The news widget: a root species article shows only the news tagged with its species, every other page all news.
 */
class SpeciesNewsTest extends TestCase
{
    use RefreshDatabase;

    private const SPECIES_HEADING = 'Новини про цей вид';

    private const EMPTY_HEADING = 'Новин про цей вид поки немає';

    private const DEFAULT_HEADING = 'Останні новини';

    private Article $root;

    private Tag $lion;

    private Tag $whiteLion;

    private Tag $tiger;

    private TagType $country;

    protected function setUp(): void
    {
        parent::setUp();

        $species = TagType::factory()->create(['name' => 'species']);
        $this->country = TagType::factory()->create(['name' => 'country']);
        $this->lion = $this->tag('lion', $species);
        $this->whiteLion = $this->tag('white-lion', $species, $this->lion);
        $this->tiger = $this->tag('tiger', $species);

        $this->root = $this->article('home', null);
    }

    public function test_species_page_shows_only_news_about_that_species(): void
    {
        $lion = $this->article('lion', $this->root);
        $this->news('Lion story', '2026-12-01', $this->lion);
        $this->news('White lion story', '2026-12-02', $this->whiteLion);
        $this->news('Lion and tiger story', '2026-12-03', $this->lion, $this->tiger);
        $this->news('Tiger story', '2026-12-04', $this->tiger);
        $this->news('Untagged story', '2026-12-05');
        $this->news('Hidden lion story', '2026-12-06', $this->lion)->update(['is_published' => false]);

        $this->get($lion->getUrl())->assertOk()
            ->assertSee(self::SPECIES_HEADING)
            ->assertDontSee(self::DEFAULT_HEADING)
            ->assertSeeInOrder([': Lion and tiger story', ': White lion story', ': Lion story'])
            ->assertDontSee(': Tiger story')
            ->assertDontSee('Untagged story')
            ->assertDontSee('Hidden lion story');
    }

    public function test_species_page_fills_the_list_past_newer_news_of_other_species(): void
    {
        $lion = $this->article('lion', $this->root);
        foreach (range(1, 7) as $day) {
            $this->news("Lion story $day", "2026-11-0$day", $this->lion);
            $this->news("Tiger story $day", "2026-12-0$day", $this->tiger);
        }

        $this->get($lion->getUrl())->assertOk()
            ->assertSeeInOrder(array_map(fn (int $day): string => "Lion story $day", range(7, 2)))
            ->assertDontSee('Lion story 1')
            ->assertDontSee('Tiger story');
    }

    public function test_species_without_news_says_so(): void
    {
        $lion = $this->article('lion', $this->root);
        $this->news('Tiger story', '2026-12-04', $this->tiger);

        $this->get($lion->getUrl())->assertOk()
            ->assertSee(self::SPECIES_HEADING)
            ->assertSee(self::EMPTY_HEADING)
            ->assertDontSee('Tiger story');
    }

    public function test_other_pages_show_all_news(): void
    {
        $lion = $this->article('lion', $this->root);
        $this->tag('georgia', $this->country);
        $lionNews = $this->news('Lion story', '2026-12-01', $this->lion)->fresh(); // year, month and day are generated
        $this->news('Tiger story', '2026-12-02', $this->tiger);

        $pages = [
            'frontpage' => '/',
            'news' => $lionNews->getUrl(),
            'tags' => '/tags',
            'root article without a tag' => $this->article('about', $this->root)->getUrl(),
            'root article with a country slug' => $this->article('georgia', $this->root)->getUrl(),
            'article under a species, with a species slug' => $this->article('tiger', $lion)->getUrl(),
        ];

        foreach ($pages as $name => $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString(self::DEFAULT_HEADING, $html, $name);
            $this->assertStringNotContainsString(self::SPECIES_HEADING, $html, $name);
            $this->assertStringContainsString(': Lion story', $html, $name);
            $this->assertStringContainsString(': Tiger story', $html, $name);
        }
    }

    public function test_a_visitor_cannot_change_the_filter(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(LatestNews::class, ['tagIds' => [$this->lion->id]])->set('tagIds', null);
    }

    private function tag(string $slug, TagType $type, ?Tag $parent = null): Tag
    {
        return Tag::factory()->create(['slug' => $slug, 'name' => $slug, 'type_id' => $type->id, 'parent_id' => $parent?->id]);
    }

    private function article(string $slug, ?Article $parent): Article
    {
        return Article::factory()->create([
            'parent_id' => $parent?->id,
            'slug' => $slug,
            'title' => "Article $slug",
            'is_published' => true,
        ]);
    }

    private function news(string $title, string $date, Tag ...$tags): News
    {
        $news = News::withoutEvents(fn () => News::factory()->create([
            'title' => $title,
            'date' => $date,
            'source_url' => 'https://example.com/a',
            'is_published' => true,
            'is_original' => true,
        ]));
        $news->tags()->attach(array_map(fn (Tag $tag): int => $tag->id, $tags));

        return $news;
    }
}
