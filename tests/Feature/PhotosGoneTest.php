<?php

namespace Tests\Feature;

use App\Helpers\FlickrPhoto;
use App\Mcp\Tools\ArtisanTool;
use App\Models\Photo;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** photos:gone asks Flickr about the published photos and lists the missing ones. */
class PhotosGoneTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    /** @var array<string, array|Closure> the answers by the photo's number; an existing photo by default */
    private array $answers = [];

    /** @var string[] */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir() . '/photos-gone-' . bin2hex(random_bytes(4));
        $this->app->useStoragePath($this->storage); // the state file
        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $number = basename($request->url(), '_a_z.jpg');
            $this->asked[] = $request->method() . ' ' . $number;
            $answer = $this->answers[$number] ?? [200, ['Content-Type' => 'image/jpeg']];

            return $answer instanceof Closure ? $answer($request) : Http::response('', ...$answer);
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    public function test_it_lists_the_gone_photos_and_changes_nothing(): void
    {
        [$first, $gone, $placeholder, $hidden] = $this->photos(4);
        $gone->update(['name' => "Рись <info>на\nснігу</info>", 'author_name' => "To\u{1b}[31mm\u{9b}\u{7}"]);
        $hidden->update(['is_published' => false]);
        $this->answers = [
            2 => [404],
            3 => [302, ['Location' => 'https://s.yimg.com/pw/images/en-us/photo_unavailable_z.png']],
            4 => [404],
        ];
        $before = Photo::query()->orderBy('id')->get()->toArray();

        $output = $this->check(0);

        $this->assertStringContainsString('3 photos checked by ', $output);
        $this->assertStringContainsString(': 2 gone, 0 could not be checked.', $output);
        $this->assertStringContainsString("GONE $gone->id | Рись <info>на снігу</info> | To [31mm | $gone->flickr_link\n", $output);
        $this->assertStringContainsString("GONE $placeholder->id |", $output);
        $this->assertStringNotContainsString("GONE $first->id |", $output);
        $this->assertStringNotContainsString("GONE $hidden->id |", $output);
        // Gone only after a second, full request.
        $this->assertSame(['HEAD 1', 'HEAD 2', 'GET 2', 'HEAD 3', 'GET 3'], $this->asked);
        $this->assertSame($before, Photo::query()->orderBy('id')->get()->toArray());
    }

    #[DataProvider('unclearAnswers')]
    public function test_an_unclear_answer_is_not_gone(array|string $answer, string $reason): void
    {
        $this->photos(2);
        $this->answers[1] = $answer === 'no answer' ? fn () => throw new ConnectionException('timeout') : $answer;

        $output = $this->check(0);

        $this->assertStringContainsString('2 photos checked', $output);
        $this->assertStringContainsString(': 0 gone, 1 could not be checked.', $output);
        $this->assertStringContainsString("Not checked ($reason): 1, ids " . Photo::query()->min('id'), $output);
    }

    public static function unclearAnswers(): array
    {
        return [
            'network' => ['no answer', 'no answer'],
            '500' => [[500], 'answer 500'],
            '503' => [[503], 'answer 503'],
            '403' => [[403], 'answer 403'],
            'redirect elsewhere' => [[302, ['Location' => 'https://www.flickr.com/']], 'answer 302'],
            'redirect without an address' => [[301], 'answer 301'],
            'an unreadable type' => [[200, ['Content-Type' => "\xff\xfe/x"]], 'answer 200, no clear type'],
            'a page instead of a picture' => [[200, ['Content-Type' => 'text/html; charset=utf-8']], 'answer 200, text/html'],
        ];
    }

    public function test_a_photo_that_answers_the_second_time_is_there(): void
    {
        $this->photos(2);
        $this->answers[1] = fn (Request $request) => $request->method() === 'HEAD'
            ? Http::response('', 404) : Http::response('x', 200, ['Content-Type' => 'image/jpeg']);
        $tries = 0;
        $this->answers[2] = function () use (&$tries) {
            return $tries++ ? Http::response('', 200, ['Content-Type' => 'image/jpeg']) : Http::response('', 502);
        };

        $this->assertStringContainsString(': 0 gone, 0 could not be checked.', $this->check(0));
    }

    public function test_only_flickrs_image_host_is_asked(): void
    {
        $urls = [
            'http://live.staticflickr.com/1/1_a_z.jpg',
            'https://example.com/1_a_z.jpg',
            'https://live.staticflickr.com.example.com/1_a_z.jpg',
            'https://live.staticflickr.com@example.com/1_a_z.jpg',
            'https://live.staticflickr.com:8080/1_a_z.jpg',
            'https://live.staticflickr.com/1/../1_a_z.jpg',
            'https://live.staticflickr.com/1_a_z.jpg?x=1',
            "https://live.staticflickr.com/1_a_z.jpg\n",
            'https://127.0.0.1/1_a_z.jpg',
            '',
        ];
        foreach ([...$urls, ...$urls] as $url) { // more in a row than stop a check
            Photo::factory()->create(['thumbnail_url' => $url]);
        }

        $output = $this->check(0);

        $this->assertSame([], $this->asked);
        $this->assertStringContainsString('Not checked (not a Flickr image address): 20', $output);
        $this->assertSame(FlickrPhoto::THERE, FlickrPhoto::check('https://farm9.staticflickr.com/8/1_a_z.jpg')[0]);
    }

    public function test_it_waits_when_flickr_asks_to_slow_down(): void
    {
        $this->photos(2);
        $tries = 0;
        $this->answers[1] = function () use (&$tries) {
            return $tries++ < 2 ? Http::response('', 429, $tries === 1 ? ['Retry-After' => '90'] : [])
                : Http::response('', 200, ['Content-Type' => 'image/jpeg']);
        };

        $this->assertStringContainsString('2 photos checked by', $this->check(0));
        Sleep::assertSequence([
            Sleep::for(90)->seconds(),
            Sleep::for(300)->seconds(),
            Sleep::for(2000)->milliseconds(), // twice as slow after each time
            Sleep::for(2000)->milliseconds(),
        ]);
    }

    public function test_it_stops_when_the_limit_stays_and_goes_on_later(): void
    {
        $photos = $this->photos(4);
        $this->answers = [1 => [410], 3 => [429]];

        $output = $this->check(1);

        $this->assertStringContainsString('2 photos checked so far: 1 gone, 0 could not be checked.', $output);
        $this->assertStringContainsString("GONE {$photos[0]->id} |", $output);
        $this->assertStringContainsString('STOPPED: Flickr keeps answering "too many requests"', $output);
        $this->assertNotContains('HEAD 4', $this->asked);

        $this->asked = [];
        $this->answers = [4 => [404]];
        $output = $this->check(0);

        $this->assertStringContainsString('Going on after 2 photos, 2 to check.', $output);
        $this->assertSame(['HEAD 3', 'HEAD 4', 'GET 4'], $this->asked);
        $this->assertStringContainsString('4 photos checked by', $output);
        $this->assertStringContainsString("GONE {$photos[0]->id} |", $output);
        $this->assertStringContainsString("GONE {$photos[3]->id} |", $output);

        // A finished check starts over.
        $this->asked = [];
        $this->check(0);
        $this->assertContains('HEAD 1', $this->asked);
    }

    public function test_a_long_wait_stops_it_at_once(): void
    {
        $this->photos(1);
        foreach (['3600', gmdate('D, d M Y H:i:s', time() + 3600) . ' GMT'] as $retryAfter) {
            $this->answers[1] = [429, ['Retry-After' => $retryAfter]];
            $this->check(1);
        }

        $this->assertSame(['HEAD 1', 'HEAD 1'], $this->asked);
        Sleep::assertNeverSlept();
    }

    public function test_it_stops_when_nothing_answers_and_asks_again_about_those_photos(): void
    {
        $this->photos(14);
        $this->answers = array_fill_keys(range(3, 14), [403]);

        $output = $this->check(1);

        $this->assertStringContainsString('STOPPED: 10 photos in a row without a clear answer, the last one: answer 403', $output);
        $this->assertStringContainsString('2 photos checked so far: 0 gone, 0 could not be checked.', $output);
        $this->assertCount(12, $this->asked);

        $this->asked = $this->answers = [];
        $this->assertStringContainsString('14 photos checked by', $this->check(0));
        $this->assertSame('HEAD 3', $this->asked[0]);
    }

    public function test_the_next_run_gets_past_photos_that_stay_unclear(): void
    {
        $photos = $this->photos(30);
        $this->answers = array_fill_keys(range(3, 14), [403]) + [20 => [404]];

        $this->check(1); // 3-12
        $this->asked = [];
        $output = $this->check(0);

        $this->assertSame('HEAD 3', $this->asked[0]);
        $this->assertStringContainsString('30 photos checked by', $output);
        $this->assertStringContainsString(': 1 gone, 12 could not be checked.', $output);
        $this->assertStringContainsString("Not checked (answer 403): 12, ids {$photos[2]->id},", $output);

        // Refused every time: each run gets ten further and says so.
        $this->answers = array_fill_keys(range(1, 30), [403]);
        foreach ([0, 10, 20] as $checked) {
            $this->assertStringContainsString("$checked photos checked so far", $this->check(1));
        }
        $this->assertStringContainsString(': 0 gone, 30 could not be checked.', $this->check(0));
    }

    public function test_it_stops_when_flickr_lets_it_through_only_after_waits(): void
    {
        $this->photos(10);
        $asked = [];
        $this->answers = array_fill_keys(range(1, 10), function (Request $request) use (&$asked) {
            $again = in_array($request->url(), $asked, true);
            $asked[] = $request->url();

            return $again ? Http::response('', 200, ['Content-Type' => 'image/jpeg']) : Http::response('', 429);
        });

        $output = $this->check(1);

        $this->assertSame(5, substr_count($output, 'waiting 60 s'));
        $this->assertStringContainsString('5 photos checked so far', $output);
        $this->assertStringContainsString('STOPPED: Flickr keeps answering "too many requests"', $output);
        $this->assertStringContainsString('10 photos checked by', $this->check(0)); // the sixth was asked about already
    }

    public function test_a_killed_check_keeps_what_it_found(): void
    {
        $photos = $this->photos(3);
        $this->answers = [1 => [404], 3 => fn () => throw new \RuntimeException('killed')];
        try {
            Artisan::call('photos:gone');
            $this->fail('not killed');
        } catch (\RuntimeException) {
        }

        $output = $this->check(0, ['--page' => '1']);
        $this->assertStringContainsString('2 photos checked so far: 1 gone', $output);
        $this->assertStringContainsString("GONE {$photos[0]->id} |", $output);

        $this->asked = $this->answers = [];
        $this->check(0);
        $this->assertSame(['HEAD 3'], $this->asked);
    }

    public function test_fresh_starts_over(): void
    {
        $this->photos(2);
        $this->answers = [1 => [404], 2 => [429]];
        $this->check(1);
        $this->asked = $this->answers = [];

        $this->assertStringContainsString('2 photos checked by', $output = $this->check(0, ['--fresh' => true]));
        $this->assertStringContainsString(': 0 gone', $output);
        $this->assertSame(['HEAD 1', 'HEAD 2'], $this->asked);
    }

    public function test_a_long_list_comes_in_pages_without_asking_again(): void
    {
        $photos = $this->photos(130);
        $this->answers = array_fill_keys(range(1, 130), [404]);

        $output = $this->check(0);
        $this->assertSame(100, substr_count($output, 'GONE '));
        $this->assertStringContainsString('Page 1 of 2', $output);

        $this->asked = [];
        $output = $this->check(0, ['--page' => '2']);
        $this->assertSame(30, substr_count($output, 'GONE '));
        $this->assertStringContainsString("GONE {$photos[129]->id} |", $output);
        $this->assertStringContainsString('130 photos checked by', $output);
        $this->assertStringContainsString('Page 2 of 2', $this->check(0, ['--page' => '9223372036854775807']));
        $this->assertStringContainsString('Page 1 of 2', $this->check(0, ['--page' => '-5']));
        $this->assertSame([], $this->asked);
    }

    public function test_the_pause_has_a_floor(): void
    {
        $this->photos(1);
        $this->check(0, ['--pause' => '0']);

        Sleep::assertSequence([Sleep::for(200)->milliseconds()]);
    }

    public function test_it_can_be_run_through_the_connector(): void
    {
        $this->assertContains('photos:gone', ArtisanTool::COMMANDS);
        $this->assertArrayHasKey('photos:gone', Artisan::all());
    }

    private function check(int $code, array $options = []): string
    {
        $this->assertSame($code, Artisan::call('photos:gone', $options));

        return Artisan::output();
    }

    /** @return Photo[] */
    private function photos(int $count): array
    {
        return array_map(
            fn (int $i): Photo => Photo::factory()->create(['thumbnail_url' => "https://live.staticflickr.com/65535/{$i}_a_z.jpg"]),
            range(1, $count)
        );
    }
}
