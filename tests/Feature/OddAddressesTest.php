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
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/** A missing page answers 404 at its own address, and an odd address never answers 500. */
class OddAddressesTest extends TestCase
{
    use RefreshDatabase;

    private const NOT_FOUND = 'looking for cannot be found';

    protected function setUp(): void
    {
        parent::setUp();

        // HasCustomSEO registers its hook once per class in a static flag, which outlives a test.
        foreach ([ListNews::class, ListTags::class, Tags::class, ListPhotos::class] as $page) {
            (new ReflectionProperty($page, 'hasRegistredSEO'))->setValue(null, false);
        }

        $home = Article::factory()->create(['parent_id' => null, 'slug' => 'home', 'is_published' => true]);
        $lion = Article::factory()->create(['parent_id' => $home->id, 'slug' => 'lion', 'title' => 'Стаття про лева', 'is_published' => true]);
        Article::factory()->create(['parent_id' => $lion->id, 'slug' => 'white', 'title' => 'Стаття про білого лева', 'is_published' => true]);
        Article::factory()->create(['parent_id' => $home->id, 'slug' => 'hidden', 'is_published' => false]);

        $type = TagType::factory()->create();
        $tag = Tag::factory()->create(['type_id' => $type->id, 'slug' => 'lion', 'name' => 'лев', 'parent_id' => null]);
        Tag::factory()->create(['type_id' => $type->id, 'slug' => 'empty', 'name' => 'порожній', 'parent_id' => null]);
        foreach (range(1, 12) as $i) {
            $this->news(sprintf('Новина №%02d', $i), "news-$i", sprintf('2026-02-%02d', $i))->tags()->attach($tag);
        }
        $this->news('Торішня новина', 'old', '2025-02-01');
        $this->news('Прихована новина', 'hidden', '2026-02-01', false);
    }

    #[DataProvider('missing')]
    public function test_a_missing_page_answers_404_at_its_own_address(string $address): void
    {
        $this->get($address)->assertNotFound()->assertSee(self::NOT_FOUND)->assertSee('fi-topbar', false);
    }

    public static function missing(): array
    {
        return array_map(fn (string $address): array => [$address], [
            'the page itself' => '/404',
            'no such article' => '/nope',
            'no such article under one that is there' => '/lion/nope',
            'an unpublished article' => '/hidden',
            'deeper than the articles go' => '/a/b/c/d/e/f/g',
            'no such news' => '/news/2026/02/01/nope',
            'news of another day' => '/news/2026/02/02/news-1',
            'unpublished news' => '/news/2026/02/01/hidden',
            'no such tag' => '/tags/nope',
            'not a year' => '/news/ab',
            'a year of five digits' => '/news/20261',
            'not a month' => '/news/2026/ab',
            'no such month' => '/news/2026/13',
            'a month of one digit' => '/news/2026/2',
            'not a day' => '/news/2026/02/ab',
            'no such day' => '/news/2026/02/30',
            'a line break' => '/news/2026/02%0A',
        ]);
    }

    #[DataProvider('present')]
    public function test_a_page_that_is_there_still_opens(string $address, string $text): void
    {
        $this->get($address)->assertOk()->assertSee($text)->assertDontSee(self::NOT_FOUND);
    }

    public static function present(): array
    {
        return [
            ['/lion', 'Стаття про лева'],
            ['/lion/white', 'Стаття про білого лева'],
            ['/news', 'Новина №12'],
            ['/news/2026', 'Новина №12'],
            ['/news/2026/02', 'Новина №12'],
            ['/news/2026/02/01', 'Новина №01'],
            ['/news/2028/02/29', '2028'], // a real day without news: an empty list
            ['/news/2026/02/01/news-1', 'Новина №01'],
            ['/tags/lion', 'Новина №12'],
            ['/tags/empty', 'порожній'],
            ['/photos', 'Фотогалерея'],
        ];
    }

    #[DataProvider('odd')]
    public function test_an_odd_query_changes_nothing(string $address, string $text): void
    {
        $this->get($address)->assertOk()->assertSee($text);
    }

    public static function odd(): array
    {
        $cases = [];
        foreach (['page[]=2', 'page=abc', 'year[]=1', 'month=ab', 'day[a][b]=1', 'tableSearch[]=1', 'tableSortColumn[]=1',
            'tableSortDirection[]=1', 'tableGrouping[]=1', 'tableGroupingDirection[]=1', 'tableFilters=abc', 'activeTab[]=1',
            'isTableReordering[]=1', 'tableSearch={"a":1}'] as $query) {
            $cases["news, $query"] = ["/news/2026?$query", 'Новина №12'];
        }
        foreach (['page[]=1', 'slug[]=1', 'slug=empty', 'tableSearch[]=1', 'tableFilters=1'] as $query) {
            $cases["tag, $query"] = ["/tags/lion?$query", 'Новина №12'];
        }

        return $cases + [
            'tags' => ['/tags?page[]=2', 'Теґи'],
            'photos' => ['/photos?page[]=2', 'Фотогалерея'],
            'article' => ['/lion?slug2[]=1', 'Стаття про лева'],
            'article, relation manager' => ['/lion?activeRelationManager[]=1', 'Стаття про лева'],
            'news item, relation manager' => ['/news/2026/02/01/news-1?activeRelationManager[]=1', 'Новина №01'],
            'news item' => ['/news/2026/02/01/news-1?year[]=1&month=ab', 'Новина №01'],
        ];
    }

    public function test_the_canonical_address_has_only_a_whole_page_number(): void
    {
        foreach (['?page=2' => '?page=2', '?page=1' => '', '?page=abc' => '', '?page[]=2' => ''] as $query => $canonical) {
            (new ReflectionProperty(ListNews::class, 'hasRegistredSEO'))->setValue(null, false);
            $this->get("/news/2026$query")->assertOk()->assertSee('rel="canonical" href="' . url("/news/2026$canonical") . '"', false);
        }
    }

    public function test_other_kinds_of_requests(): void
    {
        $this->getJson('/nope')->assertNotFound()->assertExactJson(['message' => 'Not Found']);
        $this->get('/403')->assertForbidden()->assertSee('looking for cannot be accessed');

        // Livewire opens the page it was sent to only when that answers 200; the browser then gets the 404.
        $this->get('/nope', ['X-Livewire' => '1'])->assertRedirect('/404');
        $this->get('/404', ['X-Livewire' => '1'])->assertOk()->assertSee(self::NOT_FOUND);
    }

    public function test_the_admin_panel_answers_as_before(): void
    {
        $this->get('/admin/404')->assertRedirect('/admin/login');
        $this->get('/filament/exports/1/download')->assertRedirect('/admin/login');
        $this->get('/admin/nope')->assertRedirect('/admin/404');

        $this->actingAs(User::factory()->create(['id' => 1]));
        $this->get('/admin/404')->assertOk()->assertSee(self::NOT_FOUND);
        $this->get('/admin/news/999999/edit')->assertRedirect('/admin/404');
    }

    public function test_a_list_keeps_its_year_and_its_tag_on_the_next_page(): void
    {
        foreach (['/news/2026', '/tags/lion'] as $address) {
            $html = $this->livewire($this->get($address), 'gotoPage', [2])->assertOk()->json('components.0.effects.html');
            $this->assertStringContainsString('Новина №01', $html);
            $this->assertStringNotContainsString('Новина №12', $html);
            $this->assertStringNotContainsString('Торішня новина', $html);
        }
    }

    public function test_an_open_news_page_still_answers_and_leads_to_404_once_the_news_is_deleted(): void
    {
        $page = $this->get('/news/2026/02/01/news-1')->assertOk();

        $this->livewire($page)->assertOk();

        News::withoutEvents(fn () => News::where('slug', 'news-1')->first()->delete());
        $this->livewire($page)->assertRedirect('/404');
    }

    /** The menu, the search and the page itself keep working on an error page, at an address of an article and of none. */
    public function test_the_error_page_is_a_live_page(): void
    {
        foreach (['/nope', '/tags/nope', '/a/b/c/d/e/f/g'] as $address) {
            $page = $this->get($address)->assertNotFound();
            $this->assertHasLivewireOnce($page);
            $this->livewire($page, component: 'app.filament.app.pages.page-not-found-page')->assertOk();
            $this->livewire($page, component: 'filament.livewire.global-search')->assertOk();
        }
    }

    public function test_the_other_answers_of_the_error_page_have_the_scripts_too(): void
    {
        // First the 200, which gets them from Livewire: it remembers for the whole test that they were given out.
        $this->assertHasLivewireOnce($this->get('/404', ['X-Livewire' => '1'])->assertOk());
        $this->assertHasLivewireOnce($this->get('/404')->assertNotFound());
        $this->assertHasLivewireOnce($this->get('/403')->assertForbidden());
    }

    public function test_the_month_has_its_name_on_the_last_day_of_a_month_too(): void
    {
        $this->travelTo('2026-12-31 12:00');
        app()->setLocale('uk');

        $this->get('/news/2026/02')->assertOk()->assertSee('лютий 2026')->assertDontSee('березень');
        $this->get('/news/2026/02/01')->assertOk()->assertSee('1 лютого 2026')->assertDontSee('березень');
        $this->get('/news/2026/02/01/news-1')->assertOk()->assertSee('лютий')->assertDontSee('березень');
    }

    /** What route:cache keeps of the route for the deepest addresses still answers 404. */
    public function test_the_fallback_route_survives_the_route_cache(): void
    {
        $route = collect(Route::getRoutes()->getRoutes())->sole(fn (RoutingRoute $route): bool => $route->isFallback);
        $route->prepareForSerialization();

        $this->expectException(NotFoundHttpException::class);
        $route->setContainer($this->app)->bind(Request::create('/a/b/c/d/e/f/g'))->run();
    }

    public function test_a_broken_livewire_request_is_refused(): void
    {
        $this->post('/livewire/update')->assertNotFound();
        $this->postJson('/livewire/update')->assertNotFound();
    }

    /** Livewire's script (Alpine with it) and styles, which the menu and the search need. */
    private function assertHasLivewireOnce(TestResponse $page): void
    {
        $html = $page->getContent();
        $this->assertSame(1, preg_match_all('#<script[^>]+src="[^"]*/livewire(\.min)?\.js#', $html));
        $this->assertSame(1, substr_count($html, '--livewire-progress-bar-color:'));
    }

    /** What the browser sends for the page's own component (or another one on it): a call of its method, or only a refresh. */
    private function livewire(TestResponse $page, string $method = '', array $params = [], string $component = 'app.filament.app.resources.*.pages.*'): TestResponse
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $snapshots = array_filter(
            array_map(fn (string $snapshot): string => html_entity_decode($snapshot, ENT_QUOTES), $matches[1]),
            fn (string $snapshot): bool => Str::is($component, json_decode($snapshot, true)['memo']['name']),
        );
        $this->assertCount(1, $snapshots);

        return $this->postJson('/livewire/update', ['components' => [[
            'snapshot' => reset($snapshots),
            'updates' => [],
            'calls' => $method === '' ? [] : [['path' => '', 'method' => $method, 'params' => $params]],
        ]]], ['X-Livewire' => '1']);
    }

    private function news(string $title, string $slug, string $date, bool $published = true): News
    {
        return News::withoutEvents(fn () => News::factory()->create([
            'title' => $title,
            'slug' => $slug,
            'date' => $date,
            'content' => '<p>Текст</p>',
            'source_url' => 'https://example.com/a',
            'is_published' => $published,
            'is_original' => true,
        ]));
    }
}
