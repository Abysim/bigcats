<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\View\ViewException;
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
