<?php

namespace Tests\Feature;

use App\Filament\App\Resources\NewsResource\Pages\ListNews;
use App\Filament\App\Resources\PhotoResource\Pages\ListPhotos;
use App\Filament\App\Resources\TagResource\Pages\ListTags;
use App\Filament\App\Resources\TagResource\Pages\Tags;
use App\Models\Article;
use App\Models\News;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every page must have exactly one <title>: the site's SEO tags print one at HEAD_START, and the
 * forked Filament base layout (resources/views/vendor/filament-panels/components/layout/base.blade.php)
 * prints its own only when they don't.
 */
class PageTitleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // HasCustomSEO registers its hook once per class in a static flag, which outlives a test.
        foreach ([ListNews::class, ListTags::class, ListPhotos::class, Tags::class] as $page) {
            $property = new \ReflectionProperty($page, 'hasRegistredSEO');
            $property->setValue(null, false);
        }

        $root = Article::withoutEvents(fn () => Article::factory()->create([
            'parent_id' => null,
            'is_published' => true,
            'slug' => 'root',
        ]));
        Article::withoutEvents(fn () => Article::factory()->create([
            'parent_id' => $root->id,
            'is_published' => true,
            'slug' => 'lion',
            'title' => 'Лев',
        ]));
        News::withoutEvents(fn () => News::factory()->create([
            'is_published' => true,
            'is_original' => true,
            'source_url' => 'https://example.com/a',
            'date' => '2026-12-01',
            'slug' => 'original',
            'title' => 'Оригінальна новина',
        ]));
        News::withoutEvents(fn () => News::factory()->create([
            'is_published' => true,
            'is_original' => false,
            'source_url' => 'https://example.com/b',
            'date' => '2026-12-02',
            'slug' => 'translated',
            'title' => 'Перекладена новина',
        ]));
    }

    public static function publicPages(): array
    {
        return [
            'homepage' => ['/', null],
            'article' => ['/lion', 'Лев'],
            'original news' => ['/news/2026/12/01/original', 'Оригінальна новина'],
            'noindex news' => ['/news/2026/12/02/translated', 'Перекладена новина'],
            'news list' => ['/news', 'Новини'],
            'news by date' => ['/news/2026', null],
            'photos' => ['/photos', 'Фотогалерея'],
            'tags' => ['/tags', 'Теґи'],
        ];
    }

    #[DataProvider('publicPages')]
    public function test_public_page_has_one_title_from_the_seo_tags(string $url, ?string $expected): void
    {
        $response = $this->get($url);

        $response->assertOk();
        $titles = $this->titles($response->getContent());
        $this->assertCount(1, $titles, "$url: " . json_encode($titles, JSON_UNESCAPED_UNICODE));
        if ($expected !== null) {
            $this->assertSame($expected . ' | ' . config('app.name'), $titles[0]);
        }
    }

    public function test_homepage_title_is_the_configured_homepage_title(): void
    {
        $titles = $this->titles($this->get('/')->getContent());

        $this->assertSame([config('seo.title.homepage_title')], $titles);
    }

    public function test_admin_page_without_seo_tags_keeps_filaments_title(): void
    {
        $titles = $this->titles($this->get('/admin/login')->getContent());

        $this->assertCount(1, $titles);
        $this->assertStringEndsWith(' - ' . config('app.name'), $titles[0]);
    }

    /**
     * @return list<string>
     */
    private function titles(string $html): array
    {
        $head = strstr($html, '</head>', true) ?: $html;
        preg_match_all('#<title\b[^>]*>(.*?)</title>#s', $head, $matches);

        return array_map(
            fn (string $title) => trim(preg_replace('/\s+/u', ' ', html_entity_decode($title))),
            $matches[1],
        );
    }
}
