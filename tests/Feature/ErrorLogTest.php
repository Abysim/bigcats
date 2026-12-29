<?php

namespace Tests\Feature;

use App\Filament\App\Resources\NewsResource\Widgets\LatestNews;
use App\Filament\App\Resources\TagResource\Widgets\TagCloud;
use App\Helpers\Thumbnail;
use App\Logging\RepeatedErrors;
use App\Models\Article;
use App\Models\News;
use App\Models\Photo;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\ViewException;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\HandleComponents;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/** What the site writes to its log about errors. */
class ErrorLogTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = tempnam(sys_get_temp_dir(), 'log');
        config(['logging.default' => 'single', 'logging.channels.single.path' => $this->file]);
    }

    protected function tearDown(): void
    {
        unlink($this->file);

        parent::tearDown();
    }

    public function test_the_same_error_is_written_ten_times_an_hour(): void
    {
        $this->reportTimes(12, fn () => new RuntimeException('перша'));
        $this->assertSame(10, $this->entries('перша'));

        $this->travel(61)->minutes();
        $this->reportTimes(1, fn () => new RuntimeException('друга'));
        $this->assertSame(1, $this->entries('друга'));
    }

    public function test_the_same_error_with_another_text(): void
    {
        $i = 0;
        $this->reportTimes(12, function () use (&$i) {
            return new RuntimeException('номер ' . ++$i);
        });

        $this->assertSame(10, $this->entries('номер'));
    }

    public function test_a_frequent_error_does_not_hide_another(): void
    {
        $this->reportTimes(12, fn () => new RuntimeException('часта'));
        $this->reportTimes(1, fn () => new RuntimeException('рідкісна'));
        $this->assertSame(1, $this->entries('рідкісна'));

        // The database reports all its errors from one place in the framework.
        $this->reportTimes(12, fn () => $this->caught(fn () => DB::select('select frequent')));
        $this->reportTimes(1, fn () => $this->caught(fn () => DB::select('select rare')));
        $this->assertSame(10, $this->entries('select frequent'));
        $this->assertSame(1, $this->entries('select rare'));
    }

    public function test_an_error_on_one_page_does_not_hide_the_same_on_another(): void
    {
        $this->actingAs(User::factory()->create(['id' => 1]));
        foreach ([Photo::class, Tag::class, Article::class, News::class] as $model) {
            $model::addGlobalScope('broken', fn (Builder $query): Builder => $query->where('no_such_column', 1));
        }

        for ($i = 0; $i < 12; $i++) {
            $this->get('/admin/photos')->assertStatus(500);
        }
        $this->assertSame(10, $this->entries('from `photos`'));
        foreach (['tags', 'articles', 'news'] as $table) {
            $this->get("/admin/$table")->assertStatus(500);
            $this->assertSame(1, $this->entries("from `$table`"), $table);
        }
    }

    public function test_widgets_and_queries_are_told_apart_but_values_are_not(): void
    {
        $sql = fn (string $sql, array $values = []) => $this->caught(fn () => DB::select($sql, $values));
        $key = RepeatedErrors::kind(...);
        $errors = [];
        foreach ([
            ['select * from `news` where `none` = ?', ['а']],
            ['select * from `news` where `none` = ? or `none` = ? limit 20', ['б', 'в']],
            ['select * from `news` where `other` = ?', ['а']],
        ] as [$query, $values]) {
            $errors[] = $sql($query, $values);
        }

        $this->assertSame($key($errors[0]), $key($errors[1]));
        $this->assertNotSame($key($errors[0]), $key($errors[2]));

        // The same error in two widgets.
        $other = new RuntimeException('не запит');
        $keys = [];
        foreach ([new LatestNews, new TagCloud] as $component) {
            HandleComponents::$componentStack = [$component];
            $keys['query'][] = $key($errors[0]);
            $keys['other'][] = $key($other);
        }
        HandleComponents::$componentStack = [];
        $this->assertNotSame(...$keys['query']);
        // Another error is one for all components.
        $this->assertSame(...$keys['other']);
    }

    public function test_each_photo_without_a_copy_has_its_line(): void
    {
        Storage::fake('public');
        for ($i = 1; $i <= 12; $i++) {
            Storage::disk('public')->put("news/$i.jpg", 'not an image');
            Thumbnail::path("news/$i.jpg");
        }

        $log = file_get_contents($this->file);
        for ($i = 1; $i <= 12; $i++) {
            $this->assertSame(1, substr_count($log, "No thumbnail for news/$i.jpg: not an image"));
        }
        $this->assertSame(10, substr_count($log, '[stacktrace]'));
    }

    public function test_the_limit_holds_without_the_database(): void
    {
        $counts = sys_get_temp_dir() . '/log-counts-' . uniqid();
        config([
            'cache.default' => 'database',
            'cache.stores.file.path' => $counts,
            'logging.counts_store' => 'file',
            // Nothing listens there.
            'database.connections.mysql.port' => 1,
        ]);
        $connection = DB::connection();
        DB::purge();

        try {
            $this->reportTimes(12, fn () => $this->caught(fn () => DB::table('news')->get()));
        } finally {
            DB::extend('mysql', fn () => $connection); // the test's own, for the end of its transaction
            DB::purge();
            File::deleteDirectory($counts);
        }

        $this->assertSame(10, $this->entries('Connection refused'));
    }

    public function test_an_error_is_written_when_its_kind_is_unknown(): void
    {
        $error = $this->caught(fn () => DB::select('select broken'));
        Livewire::shouldReceive('current')->andThrow(new RuntimeException('Livewire is broken'));

        report($error);

        $this->assertSame(1, $this->entries('select broken'));
    }

    public function test_an_entry_is_one_line_whatever_its_texts_hold(): void
    {
        $text = "a\n[2026-12-29 10:00:00] testing.ERROR: b\r\n[2026-12-29 10:00:00] testing.ERROR: c \\n[2026-12-29] d\e[31m";

        report(new ViewException($text, previous: new RuntimeException($text)));
        Log::warning($text, ['key' => $text, 'error' => new RuntimeException($text)]);
        Log::warning("{{$text}");

        $log = file_get_contents($this->file);
        $this->assertSame(3, preg_match_all('/^\[2/m', $log));
        $this->assertSame(1, preg_match_all('/^\[stacktrace\]$/m', $log));
        $this->assertDoesNotMatchRegularExpression('/^(?!\[2|\[stacktrace\]$|#\d+ ).+/m', $log);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x09\x0B-\x1F]/', $log);
    }

    public function test_a_trace_is_short_but_shows_the_way_through_the_site(): void
    {
        Article::factory()->create(['parent_id' => null]);
        News::addGlobalScope('broken', fn (Builder $query): Builder => $query->where('no_such_column', 1));

        $this->get('/news')->assertStatus(500);

        $log = file_get_contents($this->file);
        $this->assertSame(1, substr_count($log, '[stacktrace]'));
        $this->assertStringContainsString('#0 ', $log);
        $this->assertStringContainsString(base_path('app/Filament/App/Resources/NewsResource/Pages/ListNews.php') . '(', $log);
        $this->assertStringContainsString('HttpRedirectMiddleware.php(', $log, 'far from the error, but the site\'s own');
        $this->assertStringContainsString("Unknown column 'no_such_column'", $log);
        $this->assertLessThan(6000, strlen($log));
    }

    public function test_a_rejected_token_is_written_ten_times_an_hour(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->withToken("wrong-$i")->postJson('/mcp', [])->assertUnauthorized();
        }

        $this->assertSame(10, substr_count(file_get_contents($this->file), 'api token (mcp) rejected'));
    }

    public function test_errors_in_templates_are_told_apart(): void
    {
        $frequent = new RuntimeException('часта');
        $rare = new RuntimeException('рідкісна');
        foreach ([[12, $frequent], [1, $rare]] as [$times, $error]) {
            $this->reportTimes($times, fn () => new ViewException('у шаблоні', previous: $error));
        }

        $this->assertStringContainsString('рідкісна', file_get_contents($this->file));
    }

    public function test_long_messages_are_cut_and_the_trace_stays(): void
    {
        $this->reportTimes(1, fn () => new ViewException(
            'початок ' . str_repeat('я', 50000), previous: new RuntimeException('причина ' . str_repeat('я', 50000))
        ));

        $log = file_get_contents($this->file);
        $this->assertStringContainsString('початок', $log);
        $this->assertStringContainsString('причина', $log);
        $this->assertStringContainsString('[stacktrace]', $log);
        $this->assertStringContainsString(basename(__FILE__), $log);
        $this->assertLessThan(5000, substr_count($log, 'я'));
        $this->assertTrue(mb_check_encoding($log, 'UTF-8'));

        Log::warning(str_repeat('ї', 50000));
        $this->assertLessThan(1100, substr_count(file_get_contents($this->file), 'ї'));
    }

    private function reportTimes(int $times, callable $error): void
    {
        for ($i = 0; $i < $times; $i++) {
            report($error());
        }
    }

    private function caught(callable $query): Throwable
    {
        try {
            $query();
        } catch (QueryException $e) {
            return $e;
        }
        $this->fail('no error');
    }

    private function entries(string $text): int
    {
        return preg_match_all('/^\[[\d :-]+\] \w+\.ERROR: [^\n]*' . preg_quote($text, '/') . '/m', file_get_contents($this->file));
    }
}
