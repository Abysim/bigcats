<?php

namespace Tests\Feature;

use App\Helpers\ContentImages;
use App\Helpers\Thumbnail;
use App\Models\Article;
use App\Models\News;
use App\Models\Tag;
use App\Models\TagType;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/** Every page shows its photos in copies of the size the place needs. */
class PagePhotosTest extends TestCase
{
    use RefreshDatabase;

    /** As the files from the old site are called. */
    private const NAME = 'news/Фото 27.11 [1].jpg';

    private FilesystemAdapter $disk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = Storage::fake('public');
        $this->disk->put(self::NAME, $this->photo(2048, 1365));
        $this->disk->put('articles/lion.jpg', $this->photo(1920, 1280));
    }

    public function test_a_news_page_and_its_preview(): void
    {
        $news = $this->news(['content' => '<p>Text <img alt="a > b" src="/storage/' . self::NAME . '" width="auto" loading="lazy" /></p>']);

        $html = $this->get($news->getUrl())->assertOk()->getContent();

        [$main] = $this->images($html, 'alt="Caption"');
        $this->assertSame(1200, $this->width($main, 'src'));
        $this->assertStringContainsString(' 640w, ', $main);
        $this->assertStringContainsString(' 1600w"', $main);
        $this->assertStringContainsString('sizes="' . e(Thumbnail::MAIN_SIZES) . '"', $main);

        [$inline] = $this->images($html, 'alt="a > b"');
        $this->assertSame(1200, $this->width($inline, 'src'));
        $this->assertStringContainsString('srcset="', $inline);
        $this->assertStringContainsString('loading="lazy"', $inline);

        $this->assertSame(1, preg_match('#<meta property="og:image" content="([^"]+)">#', $html, $preview));
        $this->assertSame([1200, 800, IMAGETYPE_JPEG], array_slice(getimagesize($this->file($preview[1])), 0, 3));

        // The news widget on the same page.
        $this->assertStringNotContainsString('/storage/' . self::NAME, $html);
        $this->assertStringNotContainsString(rawurlencode('Фото'), $html);
    }

    public function test_the_lists(): void
    {
        $tag = Tag::factory()->create(['type_id' => TagType::factory()->create()->id, 'slug' => 'lion', 'name' => 'lion']);
        $this->news()->tags()->attach($tag);

        foreach (['/news', '/tags/lion'] as $url) {
            [$image] = $this->images($this->get($url)->assertOk()->getContent(), 'alt="Caption"');
            $this->assertSame(480, $this->width($image, 'src'), $url);
        }
    }

    public function test_the_home_page_and_an_article(): void
    {
        $this->news();
        $root = Article::factory()->create(['slug' => 'home', 'parent_id' => null, 'is_published' => true, 'image' => null]);
        Article::factory()->create([
            'slug' => 'lion', 'title' => 'Лев', 'parent_id' => $root->id, 'is_published' => true, 'is_featured' => true,
            'image' => 'articles/lion.jpg', 'image_caption' => 'Lion caption',
            'content' => '<p>Text <img alt="Inline" src="/storage/articles/lion.jpg"></p>',
        ]);

        $home = $this->get('/')->assertOk()->getContent();
        $this->assertSame(960, $this->width($this->images($home, 'alt="Лев"')[0], 'src'));
        $this->assertSame(640, $this->width($this->images($home, 'alt="Caption"')[0], 'src'));

        $article = $this->get('/lion')->assertOk()->getContent();
        $this->assertSame(1200, $this->width($this->images($article, 'alt="Lion caption"')[0], 'src'));
        $this->assertSame(1200, $this->width($this->images($article, 'alt="Inline"')[0], 'src'));
        $this->assertStringNotContainsString('articles/lion.jpg', $home . $article);
    }

    public function test_the_feed(): void
    {
        $this->news();

        $this->get('/news.xml')->assertOk()->assertSee('/storage/thumbnails/')->assertDontSee('/storage/' . self::NAME);
    }

    public function test_only_the_sites_own_photos_in_a_text_change(): void
    {
        $this->disk->put('news/light.jpg', $this->bytes(1300, 800));
        $this->disk->put('news/heavy.jpg', $this->photo(700, 400));
        $same = '<a href="/storage/articles/lion.jpg">full size</a>'
            . '<img src="https://example.com/storage/articles/lion.jpg">'
            . '<img src="/storage/../.env"><img src="/storage/news/missing.jpg"><img alt="none">'
            . '<img src="/storage/news/light.jpg">';
        $this->assertSame($same, ContentImages::shrink($same));

        // Narrower than the text: no srcset, which would stretch it.
        $this->assertMatchesRegularExpression(
            '#^<p><img class="x" src="\S+/thumbnails/\w+\.jpg" alt="&quot;"/></p>$#',
            ContentImages::shrink('<p><img class="x" src=\'' . config('app.url') . '/storage/news/heavy.jpg?v=1\' alt="&quot;"/></p>'),
        );
        $this->assertSame(
            ['articles/lion.jpg', self::NAME],
            ContentImages::paths('<img src="/storage/articles/lion.jpg"><img src="/storage/articles/lion.jpg"><img src="/storage/news/' . rawurlencode(basename(self::NAME)) . '">'),
        );
    }

    public function test_a_broken_address_in_a_text_breaks_nothing(): void
    {
        $this->disk->makeDirectory('news/folder');
        $sources = [
            "/storage/news/a\u{200B}.jpg", '/storage/news/a&#8203;.jpg', '/storage/news/a%E2%80%8B.jpg', // invisible
            "/storage/news/a\n.jpg", '/storage/news/a%0A.jpg', '/storage/news/a%00.jpg',
            '/storage/news/%94%AE%E2%AE.jpg', // not UTF-8
            '/storage/articles\lion.jpg', '/storage/news/folder', '/storage/news/', '/storage/',
        ];
        $content = implode('', array_map(fn (string $src): string => "<img src=\"$src\">", $sources));
        $this->assertSame($content, ContentImages::shrink($content));
        $this->assertSame([], ContentImages::paths("<img src=\"/storage/articles/\x94.jpg\">"));

        $news = $this->news(['content' => $content]);
        Exceptions::fake();
        $this->get($news->getUrl())->assertOk();
        $this->get('/news.xml')->assertOk();
        $this->artisan('thumbnails:make')->assertSuccessful();
        Exceptions::assertNotReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'No thumbnail'));
    }

    public function test_only_the_src_attribute_changes(): void
    {
        $this->assertMatchesRegularExpression(
            '#^<img alt="see src=\'/storage/articles/lion\.jpg\' there" src="\S+/thumbnails/\w+\.jpg" srcset="[^"]+" sizes="[^"]+">$#',
            ContentImages::shrink('<img alt="see src=\'/storage/articles/lion.jpg\' there" src="/storage/articles/lion.jpg">'),
        );
        $foreign = '<img src="https://example.com/resize/' . config('app.url') . '/storage/articles/lion.jpg">';
        $this->assertSame($foreign, ContentImages::shrink($foreign));
    }

    public function test_an_animated_gif_keeps_moving_on_the_page(): void
    {
        $stream = fopen('php://temp', 'r+b');
        imagegif(imagecreatetruecolor(1400, 800), $stream);
        $this->disk->put('news/a.gif', str_pad(stream_get_contents($stream, offset: 0), 2 * 1024 * 1024, "\0"));
        $news = $this->news(['image' => 'news/a.gif', 'content' => '<img alt="Inline" src="/storage/news/a.gif">']);

        foreach ([1, 2] as $visit) { // the first one makes the preview
            $html = $this->get($news->getUrl())->assertOk()->getContent();
            foreach (['alt="Caption"', 'alt="Inline"'] as $alt) {
                $this->assertStringContainsString('/storage/news/a.gif"', $this->images($html, $alt)[0], "visit $visit");
            }
            $this->assertMatchesRegularExpression('#<meta property="og:image" content="[^"]+/thumbnails/\w+\.jpg">#', $html);
        }
    }

    public function test_the_command_makes_the_copies_that_the_pages_need(): void
    {
        $news = $this->news(['content' => '<img src="/storage/articles/lion.jpg">']);
        $this->news(['is_published' => false, 'image' => 'news/draft.jpg', 'slug' => 'draft']);
        $this->disk->put('news/draft.jpg', $this->photo(2000, 1000));
        Article::factory()->create(['slug' => 'home', 'parent_id' => null, 'is_published' => true, 'image' => null]);

        // 480, 640, 1200 and 1600 px of the news photo; 640, 1200 and 1600 px of the one in the text.
        $this->artisan('thumbnails:make')->expectsOutputToContain('2 photos looked at, 7 copies made, 7 in all')->assertSuccessful();
        $copies = $this->disk->allFiles(Thumbnail::DIRECTORY);

        foreach (['/', '/news', $news->getUrl(), '/news.xml'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->assertSame($copies, $this->disk->allFiles(Thumbnail::DIRECTORY));
        $this->artisan('thumbnails:make')->expectsOutputToContain('0 copies made, 7 in all')->assertSuccessful();
        $this->assertSame($this->photo(2048, 1365), $this->disk->get(self::NAME));
    }

    private function news(array $attributes = []): News
    {
        return News::withoutEvents(fn () => News::factory()->create($attributes + [
            'title' => 'Story',
            'slug' => 'story',
            'date' => '2026-12-01',
            'source_url' => 'https://example.com/a',
            'image' => self::NAME,
            'image_caption' => 'Caption',
            'content' => '<p>Text</p>',
            'is_published' => true,
            'is_original' => true,
        ]))->fresh(); // year, month and day are generated columns
    }

    /** @return string[] the page's img tags with that in them */
    private function images(string $html, string $needle): array
    {
        preg_match_all('/<img\b(?:[^>"]|"[^"]*")*>/u', $html, $tags);
        $found = array_values(array_filter($tags[0], fn (string $tag): bool => str_contains(html_entity_decode($tag), $needle)));
        $this->assertNotEmpty($found, "no image with $needle");

        return $found;
    }

    private function width(string $tag, string $attribute): int
    {
        $this->assertSame(1, preg_match("/\\s$attribute=\"([^\"]+)\"/", $tag, $m), $tag);

        return getimagesize($this->file($m[1]))[0];
    }

    private function file(string $url): string
    {
        $this->assertStringContainsString('/storage/thumbnails/', $url);

        return $this->disk->path('thumbnails/' . basename($url));
    }

    /** A picture that is heavy for its size: zeros after the end don't disturb what reads it. */
    private function photo(int $width, int $height): string
    {
        return str_pad($this->bytes($width, $height), 2 * 1024 * 1024, "\0");
    }

    private function bytes(int $width, int $height): string
    {
        $stream = fopen('php://temp', 'r+b');
        imagejpeg(imagecreatetruecolor($width, $height), $stream, 90);

        return stream_get_contents($stream, offset: 0);
    }
}
