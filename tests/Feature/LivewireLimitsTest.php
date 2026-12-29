<?php

namespace Tests\Feature;

use App\Helpers\LivewireLimits;
use App\Models\Article;
use App\Models\News;
use App\Models\Photo;
use App\Models\Tag;
use App\Models\TagType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClassConstant;
use Tests\TestCase;

/** The requests that the pages send get through, and those that no page sends don't. Over HTTP, as from the browser. */
class LivewireLimitsTest extends TestCase
{
    use RefreshDatabase;

    private const LIST = 'app.*.pages.list-news';

    private const SEARCH = 'filament.livewire.global-search';

    protected function setUp(): void
    {
        parent::setUp();

        $home = Article::factory()->create(['parent_id' => null, 'slug' => 'home', 'is_published' => true]);
        Article::factory()->create(['parent_id' => $home->id, 'slug' => 'lion', 'is_published' => true]);
        $tag = Tag::factory()->create([
            'type_id' => TagType::factory()->create()->id, 'slug' => 'lion', 'name' => 'лев', 'parent_id' => null,
        ]);
        foreach (range(1, 12) as $day) {
            News::withoutEvents(fn () => News::factory()->create([
                'title' => sprintf('Новина №%02d про лева', $day),
                'slug' => "news-$day",
                'date' => sprintf('2026-12-%02d', $day),
                'source_url' => 'https://example.com/a',
                'content' => '<p>Текст</p>',
                'is_published' => true,
                'is_original' => true,
            ]))->tags()->attach($tag);
        }
        Photo::factory()->count(50)->create(['is_published' => true]);
    }

    public function test_the_pages_call_only_the_allowed_methods(): void
    {
        $allowed = (new ReflectionClassConstant(LivewireLimits::class, 'METHODS'))->getValue();
        $called = [];
        foreach (['/', '/lion', '/news', '/news?page=2', '/news/2026/12/01/news-1', '/tags', '/tags/lion', '/photos', '/nope'] as $address) {
            $html = html_entity_decode($this->get($address)->getContent(), ENT_QUOTES);
            preg_match_all('/wire:(?:click|submit|change|keydown|init|poll)[\w.]*="(\w+)|\$wire\.(\w+)\(/', $html, $methods);
            array_push($called, ...array_filter([...$methods[1], ...$methods[2]]));
            $this->assertStringNotContainsString('__lazyLoad', $html, 'a lazy widget needs this method allowed');
        }

        $this->assertContains('loadMore', $called);
        $this->assertContains('nextPage', $called);
        $this->assertContains('previousPage', $called);
        // Filament's dialogs and sorting by hand, which a visitor never opens, and a listener.
        $called = preg_grep('/^(callMounted\w*Action|unmount\w*Action|reorderTable|on)$/', $called, PREG_GREP_INVERT);
        $this->assertSame([], array_values(array_diff($called, $allowed)));
    }

    public function test_paging_and_the_number_of_records(): void
    {
        $page = $this->get('/news');

        $this->assertStringContainsString('Новина №01', $this->html($this->livewire($page, self::LIST, ['nextPage'])));
        $this->assertStringContainsString('Новина №12', $this->html($this->livewire($this->get('/news?page=2'), self::LIST, ['previousPage'])));
        $this->assertStringContainsString('Новина №01', $this->html($this->livewire($page, self::LIST, updates: ['tableRecordsPerPage' => '25'])));
    }

    public function test_the_gallery(): void
    {
        $this->livewire($this->get('/photos'), 'app.*.pages.list-photos', ['loadMore'])->assertOk()->assertSee('photos-loaded');
    }

    public function test_the_search_takes_the_first_ten_words(): void
    {
        $page = $this->get('/news');
        $found = fn (string $search): bool => str_contains(
            $this->html($this->livewire($page, self::SEARCH, updates: ['search' => $search])), 'Новина №01'
        );

        $this->assertTrue($found('Новина №01'));
        $this->assertTrue($found("  №01 \n  лева "));
        $this->assertFalse($found('Новина тигр'));
        $this->assertFalse($found(str_repeat('Новина ', 9) . 'тигр'));
        $this->assertTrue($found(str_repeat('Новина ', 10) . 'тигр'));
        $this->assertFalse($found(str_repeat('а', 5000)));
        // And of the first 200 characters.
        $this->assertFalse($found('Новина' . str_repeat(' ', 190) . 'тигр'));
        $this->assertTrue($found('Новина' . str_repeat(' ', 194) . 'тигр'));
    }

    public function test_the_login_form_of_the_admin(): void
    {
        $user = User::factory()->create(['id' => 1]);

        $this->livewire($this->get('/admin/login'), 'filament.pages.auth.login', ['authenticate'], [
            'data.email' => $user->email, 'data.password' => 'password', 'data.remember' => true,
        ])->assertOk();

        $this->assertAuthenticatedAs($user);
    }

    public function test_the_login_form_answers_to_a_wrong_password_and_to_many_tries(): void
    {
        $user = User::factory()->create(['id' => 1]);
        $page = $this->get('/admin/login');
        $try = fn (string $password): TestResponse => $this->livewire($page, 'filament.pages.auth.login', ['authenticate'], [
            'data.email' => $user->email, 'data.password' => $password,
        ])->assertOk();

        $this->assertStringContainsString(e(__('filament-panels::pages/auth/login.messages.failed')), $this->html($try('wrong')));
        for ($i = 0; $i < 4; $i++) {
            $try('wrong');
        }
        $try('password'); // the sixth in a minute
        $this->assertGuest();

        $this->travel(61)->seconds();
        $try('password');
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_visitor_calls_nothing_else_on_the_login_page(): void
    {
        Exceptions::fake();
        $page = $this->get('/admin/login');

        foreach ([
            'filament.pages.auth.login' => ['form', 'mountFormComponentAction', 'getFormSelectOptions', '__dispatch', '_startUpload', 'noSuchMethod'],
            'filament.livewire.notifications' => ['pushNotification', 'removeNotification', '_startUpload'],
        ] as $component => $methods) {
            foreach ($methods as $method) {
                $this->livewire($page, $component, [[$method, ['x']]])->assertStatus(400);
            }
        }

        Exceptions::assertNothingReported();
    }

    public function test_notifications(): void
    {
        $this->livewire($this->get('/news'), 'filament.livewire.notifications', [['__dispatch', ['notificationsSent', []]]])->assertOk();
    }

    #[DataProvider('otherMethods')]
    public function test_a_visitor_calls_nothing_else(string $component, string $method, array $params = []): void
    {
        Exceptions::fake();

        $this->livewire($this->get('/tags/lion'), $component, [[$method, $params]])->assertStatus(400);

        Exceptions::assertNothingReported();
    }

    public static function otherMethods(): array
    {
        $list = 'app.*.pages.list-tags';
        $widget = 'app.*.widgets.tag-cloud';

        return [
            [$list, 'getTableRecords'],
            [$list, 'getAllSelectableTableRecordKeys'],
            [$list, 'getSelectedTableRecords'],
            [$list, 'mountTableBulkAction', ['delete', ['1']]],
            [$list, 'mountAction', ['x']],
            [$list, 'GOTOPAGE', [2]],
            [$list, '__dispatch', ['x', []]],
            [$list, '_startUpload', ['x', [], false]],
            [$widget, 'getTags'],
            [self::SEARCH, 'getResults'],
            'a page without its number' => [$list, 'gotoPage'],
            'a page by a name' => [$list, 'gotoPage', ['page' => 2]],
            'no pages here' => [$widget, 'nextPage', ['page']],
            'no gallery here' => [$list, 'loadMore'],
        ];
    }

    public function test_the_size_of_a_request(): void
    {
        $page = $this->get('/news');
        $updates = fn (int $count): array => array_combine(array_map(fn (int $i): string => "paginators.p$i", range(1, $count)), range(1, $count));

        $this->livewire($page, self::LIST, array_fill(0, 50, 'nextPage'))->assertOk();
        $this->livewire($page, self::LIST, array_fill(0, 51, 'nextPage'))->assertStatus(400);
        $this->livewire($page, self::LIST, updates: $updates(20))->assertOk();
        $this->livewire($page, self::LIST, updates: $updates(21))->assertStatus(400);
        $this->livewire($page, self::LIST, updates: ['paginators' => $updates(20)])->assertStatus(400);
        $this->livewire($page, self::LIST, updates: $updates(10), copies: 2)->assertOk();
        $this->livewire($page, self::LIST, updates: $updates(11), copies: 2)->assertStatus(400);
        $this->livewire($page, self::LIST, ['nextPage'], copies: 5)->assertOk();
        $this->livewire($page, self::LIST, copies: 6)->assertStatus(400);
        $this->livewire($page, self::LIST, array_fill(0, 26, 'nextPage'), copies: 2)->assertStatus(400);
        $this->livewire($page, 'filament.livewire.notifications', array_fill(0, 51, ['__dispatch', ['notificationsSent', []]]))->assertStatus(400);
    }

    public function test_the_admin_has_no_limits_in_the_admin_panel(): void
    {
        $this->actingAs(User::factory()->create(['id' => 1]));

        $page = $this->get('/admin/news')->assertOk();
        $this->livewire($page, 'app.filament.resources.*.list-news', array_fill(0, 51, 'getAllSelectableTableRecordKeys'))->assertOk();
    }

    public function test_the_admin_has_no_limits_on_the_public_pages(): void
    {
        $this->actingAs(User::factory()->create(['id' => 1]));

        $this->livewire($this->get('/news'), self::LIST, array_fill(0, 51, 'getAllSelectableTableRecordKeys'))->assertOk();
    }

    /**
     * A request to one of the page's components.
     *
     * @param  array<string | array{string, array<mixed>}>  $calls  names of methods, or names with parameters
     */
    private function livewire(TestResponse $page, string $component, array $calls = [], array $updates = [], int $copies = 1): TestResponse
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $snapshots = array_filter(
            array_map(fn (string $snapshot): string => html_entity_decode($snapshot, ENT_QUOTES), $matches[1]),
            fn (string $snapshot): bool => Str::is($component, json_decode($snapshot, true)['memo']['name']),
        );
        $this->assertCount(1, $snapshots);

        return $this->postJson('/livewire/update', ['components' => array_fill(0, $copies, [
            'snapshot' => reset($snapshots),
            'updates' => $updates,
            'calls' => array_map(fn (string | array $call): array => [
                'path' => '', 'method' => ((array) $call)[0], 'params' => ((array) $call)[1] ?? [],
            ], $calls),
        ])], ['X-Livewire' => '1']);
    }

    private function html(TestResponse $response): string
    {
        return $response->assertOk()->json('components.0.effects.html');
    }
}
