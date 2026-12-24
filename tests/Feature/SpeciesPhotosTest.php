<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Photo;
use App\Models\Tag;
use App\Models\TagType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The photos of a species below the news on its article page. */
class SpeciesPhotosTest extends TestCase
{
    use RefreshDatabase;

    private const HEADING = 'Фото цього виду';

    private Article $root;

    private TagType $species;

    private Tag $lynx;

    private Tag $caracal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->species = TagType::factory()->create(['name' => TagType::SPECIES]);
        $this->lynx = $this->tag('lynx');
        $this->caracal = $this->tag('caracal');
        $this->root = $this->article('home', null);
    }

    public function test_the_page_shows_the_species_photos_below_its_news(): void
    {
        $photo = $this->photo('Рись "Р" <b>', $this->lynx);
        $photo->update(['author_name' => 'Tom & Co']);
        $this->photo('Каракал', $this->caracal);
        $this->photo('Без теґа');
        $this->photo('Прихована рись', $this->lynx)->update(['is_published' => false]);

        $html = $this->get($this->article('lynx', $this->root)->getUrl())->assertOk()
            ->assertSeeInOrder(['Новини про цей вид', self::HEADING, '📷 Tom & Co'])
            ->assertDontSee('Каракал')
            ->assertDontSee('Без теґа')
            ->assertDontSee('Прихована рись')
            ->getContent();

        $this->assertMatchesRegularExpression('#<a\s[^>]*href="' . preg_quote($photo->flickr_link) . '" target="_blank"#', $html);
        $this->assertSame(1, preg_match('#<img[^>]*src="' . preg_quote($photo->thumbnail_url) . '"[^>]*>#u', $html, $img));
        $this->assertStringContainsString('alt="Рись &quot;Р&quot; &lt;b&gt;"', $img[0]);
        $this->assertStringContainsString('title="Рись &quot;Р&quot; &lt;b&gt; 📷 Tom &amp; Co"', $img[0]);
        $this->assertStringContainsString('loading="lazy"', $img[0]);
        // Its place is kept until it loads.
        foreach (['width: 640px;', 'max-width: 100%;', 'aspect-ratio: 640 / 427;'] as $style) {
            $this->assertStringContainsString($style, $img[0]);
        }
        $this->assertStringContainsString("onerror=\"this.closest('.fi-ta-record').hidden = true;", html_entity_decode($img[0], ENT_QUOTES));
    }

    public function test_photos_of_a_child_tag_count(): void
    {
        $lion = $this->tag('lion');
        $white = $this->photo('White lion', $this->tag('white-lion', $lion));

        $this->assertSame([$white->id], $this->article('lion', $this->root)->getSpeciesPhotoIds());
    }

    public function test_pages_without_the_species_or_its_photos_have_no_gallery(): void
    {
        $this->photo('Рись', $this->lynx);
        $lynx = $this->article('lynx', $this->root);

        $pages = [
            'species without photos' => $this->article('caracal', $this->root)->getUrl(),
            'root article without a tag' => $this->article('about', $this->root)->getUrl(),
            'article under a species, with a species slug' => $this->article('lynx', $lynx)->getUrl(),
            'frontpage' => '/',
        ];
        foreach ($pages as $name => $url) {
            $this->assertStringNotContainsString(self::HEADING, $this->get($url)->assertOk()->getContent(), $name);
        }
        $this->get($lynx->getUrl())->assertSee(self::HEADING);
    }

    public function test_photos_tagged_with_another_species_article_only_fill_the_gaps(): void
    {
        $lynx = $this->article('lynx', $this->root);
        $caracal = $this->article('caracal', $this->root);
        $both = $this->photos(3, $this->lynx, $this->caracal);
        $onlyLynx = $this->photos(6, $this->lynx);
        $onlyCaracal = $this->photos(2, $this->caracal);

        $lynx->content = $caracal->content = str_repeat('я', 8000); // 1,410 px: 4 photos of 298 px

        $this->assertEmpty(array_diff($lynx->getSpeciesPhotoIds(), $onlyLynx));
        $this->assertCount(4, $lynx->getSpeciesPhotoIds());

        $ids = $caracal->getSpeciesPhotoIds();
        $this->assertCount(4, $ids);
        $this->assertEqualsCanonicalizing($onlyCaracal, array_slice($ids, 0, 2));
        $this->assertEmpty(array_diff(array_slice($ids, 2), $both));
    }

    public function test_a_tag_without_a_published_article_is_not_another_species(): void
    {
        $lynx = $this->article('lynx', $this->root);
        $this->article('caracal', $this->root)->update(['is_published' => false]);
        $this->photos(9, $this->lynx, $this->tag('tiger'));
        $this->article('tiger', $this->root);
        $ids = $this->photos(4, $this->lynx, $this->caracal, $this->tag('panther')); // a black jaguar is also a panther

        $lynx->content = str_repeat('я', 8000);

        $this->assertEqualsCanonicalizing($ids, $lynx->getSpeciesPhotoIds());
    }

    public function test_the_choice_changes_daily_and_not_on_each_view(): void
    {
        $article = $this->article('lynx', $this->root);
        $article->content = str_repeat('я', 8000);
        $this->photos(40, $this->lynx);

        $this->travelTo('2026-12-24 01:00');
        $first = $article->getSpeciesPhotoIds();
        $this->travelTo('2026-12-24 22:00');
        $this->assertSame($first, $article->getSpeciesPhotoIds());

        $seen = [];
        foreach (range(1, 14) as $day) {
            $this->travelTo("2027-01-$day");
            $seen = [...$seen, ...$article->getSpeciesPhotoIds()];
        }
        $this->assertGreaterThan(20, count(array_unique($seen)));
    }

    public function test_the_photos_fit_beside_the_text(): void
    {
        $lynx = $this->article('lynx', $this->root);
        $caracal = $this->article('caracal', $this->root);
        $this->photos(30, $this->lynx); // 3:2, 298 px each with the frame
        $portraits = $this->photos(30, $this->caracal); // 2:3, 558 px
        Photo::query()->whereKey($portraits)->update(['thumbnail_width' => 427, 'thumbnail_height' => 640]);

        // 10,000 characters leave 1,950 px, the longest live article about 6,500 px.
        foreach ([[null, 2, 2], [100, 2, 2], [10000, 6, 3], [27000, 21, 11], [200000, 24, 24]] as [$length, $landscape, $portrait]) {
            $content = $length ? '<p title="' . str_repeat('x', 5000) . '">' . str_repeat('я', $length) . '</p>' : null;
            $lynx->content = $caracal->content = $content;
            $this->assertCount($landscape, $lynx->getSpeciesPhotoIds(), "landscape, $length");
            $this->assertCount($portrait, $caracal->getSpeciesPhotoIds(), "portrait, $length");
        }
    }

    public function test_a_photo_without_a_size_does_not_break_the_page(): void
    {
        $this->photo('Рись', $this->lynx)->update(['thumbnail_width' => 0, 'thumbnail_height' => 0]);

        $this->get($this->article('lynx', $this->root)->getUrl())->assertOk()->assertSee(self::HEADING);
    }

    private function tag(string $slug, ?Tag $parent = null): Tag
    {
        return Tag::factory()->create(['slug' => $slug, 'name' => $slug, 'type_id' => $this->species->id, 'parent_id' => $parent?->id]);
    }

    private function article(string $slug, ?Article $parent): Article
    {
        return Article::factory()->create([
            'parent_id' => $parent?->id,
            'slug' => $slug,
            'title' => "Article $slug",
            'content' => '<p>Text</p>',
            'is_published' => true,
        ]);
    }

    private function photo(string $name, Tag ...$tags): Photo
    {
        $photo = Photo::factory()->create(['name' => $name, 'thumbnail_width' => 640, 'thumbnail_height' => 427]);
        $photo->tags()->attach(array_map(fn (Tag $tag): int => $tag->id, $tags));

        return $photo;
    }

    /** @return int[] */
    private function photos(int $count, Tag ...$tags): array
    {
        return array_map(fn (int $i): int => $this->photo("Фото $i", ...$tags)->id, range(1, $count));
    }
}
