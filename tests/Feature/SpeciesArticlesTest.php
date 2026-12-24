<?php

namespace Tests\Feature;

use App\Filament\App\Resources\NewsResource\Widgets\SpeciesArticles;
use App\Models\Article;
use App\Models\News;
use App\Models\Tag;
use App\Models\TagType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The "Види" widget on a news page: the root articles of the species the news is tagged with.
 */
class SpeciesArticlesTest extends TestCase
{
    use RefreshDatabase;

    private const HEADING = 'Види';

    private Article $root;

    private TagType $species;

    private TagType $country;

    private Tag $lion;

    protected function setUp(): void
    {
        parent::setUp();

        $this->species = TagType::factory()->create(['name' => 'species']);
        $this->country = TagType::factory()->create(['name' => 'country']);
        $this->lion = $this->tag('lion', $this->species);
        $this->root = $this->article('home', null);
    }

    public function test_news_page_links_every_species_with_its_picture_above_the_news(): void
    {
        Storage::fake('public'); // a picture without a file is left out
        Storage::disk('public')->put('articles/lion.jpg', 'x');
        Storage::disk('public')->put('articles/tiger.jpg', 'x');
        $this->article('tiger', $this->root, ['title' => 'Тигр "Т"', 'image' => 'articles/tiger.jpg']);
        $this->article('lion', $this->root, ['title' => 'Лев', 'image' => 'articles/lion.jpg']);
        $this->article('lynx', $this->root, ['title' => 'Рись']);
        $news = $this->news($this->lion, $this->tag('tiger', $this->species), $this->tag('ukraine', $this->country));

        $html = $this->get($news->getUrl())->assertOk()
            ->assertSeeInOrder([self::HEADING, 'articles/lion.jpg', 'articles/tiger.jpg', 'Останні новини'])
            ->assertSee('alt="Лев"', false)
            ->assertSee('alt="Тигр &quot;Т&quot;"', false)
            ->assertDontSee('Рись')
            ->getContent();

        $this->assertMatchesRegularExpression('#<a[^>]+href="/lion"#', $html);
        $this->assertMatchesRegularExpression('#<a[^>]+href="/tiger"#', $html);
    }

    public function test_the_picture_is_a_small_copy_loaded_when_needed(): void
    {
        $disk = Storage::fake('public');
        $disk->put('articles/lion.jpg', '');
        imagejpeg(imagecreatetruecolor(2048, 1365), $disk->path('articles/lion.jpg'));
        $disk->append('articles/lion.jpg', str_repeat("\0", 2 * 1024 * 1024)); // as heavy as a real photo
        $this->article('lion', $this->root, ['title' => 'Лев', 'image' => 'articles/lion.jpg']);

        $html = $this->get($this->news($this->lion)->getUrl())->assertOk()->getContent();

        $this->assertSame(1, preg_match('#<img[^>]*alt="Лев"[^>]*>#u', $html, $img));
        $this->assertStringContainsString('/storage/thumbnails/', $img[0]);
        $this->assertStringContainsString('loading="lazy"', $img[0]);
        $this->assertStringNotContainsString('articles/lion.jpg', $html);
    }

    public function test_a_child_tag_leads_to_the_species_above_it_once(): void
    {
        $lion = $this->article('lion', $this->root);
        $whiteLion = $this->tag('white-lion', $this->species, $this->lion);

        $this->assertSame([$lion->id], $this->news($whiteLion)->getSpeciesArticleIds());
        $this->assertSame([$lion->id], $this->news($whiteLion, $this->lion)->getSpeciesArticleIds());
    }

    public function test_only_published_articles_right_under_the_frontpage_count(): void
    {
        $lion = $this->article('lion', $this->root, ['is_published' => false]);
        $this->article('tiger', $lion);
        $this->article('puma', $this->article('second-root', null));
        $this->article('georgia', $this->root);

        $news = $this->news(
            $this->lion,
            $this->tag('tiger', $this->species),
            $this->tag('puma', $this->species),
            $this->tag('georgia', $this->country),
            $this->tag('panther', $this->species),
        );

        $this->assertSame([], $news->getSpeciesArticleIds());
        $this->get($news->getUrl())->assertOk()->assertDontSee(self::HEADING)->assertSee('Останні новини');
    }

    public function test_news_without_tags_has_no_widget(): void
    {
        $this->article('lion', $this->root);

        $this->get($this->news()->getUrl())->assertOk()->assertDontSee(self::HEADING)->assertSee('Останні новини');
    }

    public function test_other_pages_have_no_widget(): void
    {
        $lion = $this->article('lion', $this->root);
        $this->news($this->lion);

        foreach (['/', $lion->getUrl(), '/tags'] as $url) {
            $this->get($url)->assertOk()->assertDontSee(self::HEADING);
        }
    }

    public function test_a_visitor_cannot_change_the_articles(): void
    {
        $hidden = $this->article('lion', $this->root, ['is_published' => false]);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(SpeciesArticles::class, ['articleIds' => []])->set('articleIds', [$hidden->id]);
    }

    private function tag(string $slug, TagType $type, ?Tag $parent = null): Tag
    {
        return Tag::factory()->create(['slug' => $slug, 'name' => $slug, 'type_id' => $type->id, 'parent_id' => $parent?->id]);
    }

    private function article(string $slug, ?Article $parent, array $attributes = []): Article
    {
        return Article::factory()->create($attributes + [
            'parent_id' => $parent?->id,
            'slug' => $slug,
            'title' => "Article $slug",
            'is_published' => true,
        ]);
    }

    private function news(Tag ...$tags): News
    {
        $news = News::withoutEvents(fn () => News::factory()->create([
            'title' => 'Story',
            'date' => '2026-12-01',
            'source_url' => 'https://example.com/a',
            'is_published' => true,
            'is_original' => true,
        ]));
        $news->tags()->attach(array_map(fn (Tag $tag): int => $tag->id, $tags));

        return $news->fresh(); // year, month and day are generated columns
    }
}
