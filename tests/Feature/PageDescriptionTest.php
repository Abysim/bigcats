<?php

namespace Tests\Feature;

use App\Filament\App\Resources\NewsResource\Pages\ListNews;
use App\Filament\App\Resources\PhotoResource\Pages\ListPhotos;
use App\Filament\App\Resources\TagResource\Pages\ListTags;
use App\Filament\App\Resources\TagResource\Pages\Tags;
use App\Models\Article;
use App\Models\News;
use App\Models\Tag;
use App\Models\TagType;
use Filament\Support\Facades\FilamentView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use ReflectionProperty;
use Tests\TestCase;

/** Each page's description comes from the page itself, for search engines and link previews alike. */
class PageDescriptionTest extends TestCase
{
    use RefreshDatabase;

    private Article $root;

    private ?array $hooks = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = $this->article(['slug' => 'home', 'title' => 'Головна', 'resume' => null, 'content' => null]);
    }

    public function test_a_news_page(): void
    {
        $news = $this->news(1, ['content' => '<h2>Рись</h2><p>Перший <b>а</b>бзац</p><p>&laquo;Другий&raquo; &quot;абзац&quot;.</p>']);

        $this->assertDescription('Перший абзац. «Другий» "абзац".', $news->getUrl());
    }

    public function test_a_news_page_without_text_has_the_sites_description(): void
    {
        $news = $this->news(1, ['content' => '<p><img src="/storage/a.jpg"></p>']);

        $this->assertDescription(config('seo.description.fallback'), $news->getUrl());
    }

    public function test_an_article_page(): void
    {
        $this->article(['slug' => 'lion', 'parent_id' => $this->root->id, 'resume' => "Лев спить.\nДовго", 'content' => '<p>Текст.</p>']);
        $this->article(['slug' => 'lynx', 'parent_id' => $this->root->id, 'resume' => '', 'content' => '<h2>Опис</h2><p>Рись полює.</p>']);

        $this->assertDescription('Лев спить. Довго.', '/lion');
        $this->assertDescription('Рись полює.', '/lynx');
    }

    public function test_the_home_page_names_the_species(): void
    {
        $this->assertDescription(config('seo.description.fallback'), '/');

        foreach (['Лев', 'Сніговий барс'] as $i => $title) {
            $this->article(['slug' => "s$i", 'title' => $title, 'parent_id' => $this->root->id, 'is_featured' => true, 'priority' => $i]);
        }
        $this->assertDescription(config('seo.description.fallback') . ': лев, сніговий барс.', '/');

        $this->root->update(['resume' => 'Свій текст.']);
        $this->assertDescription('Свій текст.', '/');
    }

    public function test_the_lists_give_the_titles_on_their_page(): void
    {
        $type = TagType::factory()->create();
        $tag = Tag::factory()->create(['type_id' => $type->id, 'slug' => 'lion', 'name' => 'лев', 'parent_id' => null]);
        Tag::factory()->create(['type_id' => $type->id, 'slug' => 'empty', 'name' => 'без новин', 'parent_id' => null]);
        foreach (range(1, 12) as $day) {
            $this->news($day)->tags()->attach($tag);
        }

        $this->assertDescription('Теґи: лев.', '/tags');
        foreach (['/news' => 'Новини', '/news/2026' => 'Новини: 2026', '/tags/lion' => 'Теґ: лев'] as $url => $heading) {
            $this->assertDescription(
                "$heading. Новина 12 про левів. Новина 11 про левів. Новина 10 про левів. Новина 9 про левів. Новина 8 про левів. Новина 7 про левів.",
                $url,
                exact: false,
            );
            $this->assertDescription("$heading. Новина 2 про левів. Новина 1 про левів.", "$url?page=2");
        }
        $this->assertDescription('Новини: ' . Carbon::parse('2026-12-03')->translatedFormat('j F Y') . '. Новина 3 про левів.', '/news/2026/12/03');
    }

    public function test_a_page_without_text_has_the_sites_description(): void
    {
        foreach (['/news', '/tags', '/photos'] as $url) {
            $this->assertDescription(config('seo.description.fallback'), $url);
        }
    }

    private function assertDescription(string $expected, string $url, bool $exact = true): void
    {
        // HasCustomSEO registers its hook once per class in a static flag, which outlives a request here.
        foreach ([ListNews::class, ListTags::class, ListPhotos::class, Tags::class] as $page) {
            (new ReflectionProperty($page, 'hasRegistredSEO'))->setValue(null, false);
        }
        $this->refreshApplicationHooks();

        $html = $this->get($url)->assertOk()->getContent();
        foreach (['name="description"', 'property="og:description"', 'name="twitter:description"'] as $attribute) {
            $this->assertSame(1, preg_match_all("/<meta $attribute content=\"([^\"]*)\">/u", $html, $found), "$url $attribute");
            $description = html_entity_decode($found[1][0], ENT_QUOTES);
            $exact ? $this->assertSame($expected, $description, $url) : $this->assertStringStartsWith($expected, $description, $url);
            $this->assertLessThanOrEqual(160, mb_strlen($description));
        }
    }

    /** The hooks of an earlier request would print its tags too. */
    private function refreshApplicationHooks(): void
    {
        $manager = FilamentView::getFacadeRoot();
        $hooks = new ReflectionProperty($manager, 'renderHooks');
        $this->hooks ??= $hooks->getValue($manager);
        $hooks->setValue($manager, $this->hooks);
    }

    private function article(array $attributes): Article
    {
        return Article::withoutEvents(fn () => Article::factory()->create($attributes + ['parent_id' => null, 'is_published' => true, 'image' => null]));
    }

    private function news(int $day, array $attributes = []): News
    {
        return News::withoutEvents(fn () => News::factory()->create($attributes + [
            'title' => "Новина $day про левів",
            'slug' => "news-$day",
            'date' => sprintf('2026-12-%02d', $day),
            'source_url' => 'https://example.com/a',
            'content' => '<p>Текст</p>',
            'is_published' => true,
            'is_original' => true,
        ]))->fresh(); // year, month and day are generated columns
    }
}
