<?php

namespace App\Console\Commands;

use App\Helpers\FlickrPhoto;
use App\Models\Photo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Lists the published photos that are gone from Flickr. Only asks and reports: no photo is changed.
 *
 * What it has found so far is kept in a file: a run that was stopped or killed goes on from the same place, and --page
 * prints its list.
 */
class PhotosGoneCommand extends Command
{
    protected $signature = 'photos:gone
        {--fresh : Start over instead of going on with a stopped check}
        {--page= : Only print this page of the list found so far, without asking Flickr}
        {--pause=500 : Milliseconds between photos, 200 at least}';

    protected $description = 'List the published photos that are gone from Flickr; changes nothing.';

    private const PER_PAGE = 100; // the MCP tool returns the last 20,000 characters of the output

    private const REPORT_EVERY = 500;

    /** Seconds to wait after "too many requests", one after another; then the check stops. */
    private const LIMIT_WAITS = [60, 300];

    /** So many waits in a run: Flickr lets the check through only now and then, it would take days. */
    private const MOST_WAITS = 5;

    /** When Flickr asks for a longer wait, the check stops at once. */
    private const LONGEST_WAIT = 900;

    /** So many photos in a row without a clear answer: something is wrong with the connection, not with the photos. */
    private const UNCLEAR_IN_A_ROW = 10;

    private array $state;

    /** The state as of the last clear answer: a check that stops goes on from it, and asks again about what follows. */
    private array $clear;

    private int $pause;

    private int $waits;

    public function handle(): int
    {
        $this->state = $this->load();

        if ($this->option('page') !== null) {
            $this->report((int) $this->option('page'));

            return self::SUCCESS;
        }

        if ($this->option('fresh') || $this->state['finished']) {
            $this->state = $this->blank();
        }
        $this->clear = $this->state;
        $this->pause = max((int) $this->option('pause'), 200);
        $this->waits = 0;

        $problem = $this->check();
        if ($problem === null) {
            $this->clear = ['finished' => now()->format('Y-m-d H:i e')] + $this->state;
        }
        $this->state = $this->clear;
        $this->save();
        $this->report();
        if ($problem !== null) {
            $this->say("STOPPED: $problem. Run photos:gone again to go on from here.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @return string|null why it had to stop before the end */
    private function check(): ?string
    {
        $query = Photo::query()->where('is_published', true);
        $left = (clone $query)->where('id', '>', $this->state['after'])->count();
        $this->say(($this->state['checked'] ? "Going on after {$this->state['checked']} photos, " : '') . "$left to check.");

        $unclear = 0;
        foreach ($query->select(['id', 'thumbnail_url'])->where('id', '>', $this->state['after'])->lazyById(200) as $photo) {
            [$verdict, $reason] = $this->askFlickr($photo->thumbnail_url);
            if ($verdict === FlickrPhoto::LIMITED) {
                return 'Flickr keeps answering "too many requests"';
            }

            $this->state['after'] = $photo->id;
            $this->state['checked']++;
            if ($verdict === FlickrPhoto::GONE) {
                $this->state['gone'][] = $photo->id;
            } elseif ($verdict !== FlickrPhoto::THERE) {
                $this->state['unknown'][$photo->id] = $reason;
            }
            if ($verdict !== FlickrPhoto::UNKNOWN || $photo->id <= $this->state['asked_twice']) {
                $this->clear = $this->state;
                $unclear = 0;
            } elseif (++$unclear >= self::UNCLEAR_IN_A_ROW) {
                // The next run asks about them once more, and goes past those that stay unclear.
                $this->clear['asked_twice'] = $photo->id;

                return "$unclear photos in a row without a clear answer, the last one: $reason";
            }

            $this->save(); // each time: the process can be killed at any moment
            if ($this->state['checked'] % self::REPORT_EVERY === 0) {
                $this->say("{$this->state['checked']} checked, " . count($this->state['gone']) . ' gone');
            }
            Sleep::for($this->pause)->milliseconds();
        }

        return null;
    }

    private function askFlickr(string $url): array
    {
        $answer = FlickrPhoto::check($url);
        if ($answer[0] === FlickrPhoto::UNKNOWN && preg_match('/^(no answer|answer 5\d\d)$/', $answer[1])) {
            Sleep::for(5)->seconds();
            $answer = FlickrPhoto::check($url);
        }
        foreach (self::LIMIT_WAITS as $wait) {
            if ($answer[0] !== FlickrPhoto::LIMITED || $this->waits >= self::MOST_WAITS) {
                break;
            }
            $wait = max($wait, self::seconds($answer[1]));
            if ($wait > self::LONGEST_WAIT) {
                break; // not worth holding the process
            }
            $this->say("Flickr asks to slow down, waiting $wait s");
            $this->waits++;
            $this->pause = min($this->pause * 2, 2000);
            Sleep::for($wait)->seconds();
            $answer = FlickrPhoto::check($url);
        }

        return $answer;
    }

    /** Of a Retry-After header: a number or a date. */
    private static function seconds(string $retryAfter): int
    {
        return is_numeric($retryAfter) ? (int) $retryAfter : (int) strtotime($retryAfter) - time();
    }

    private function report(int $page = 1): void
    {
        $gone = $this->state['gone'];
        $unknown = $this->state['unknown'];
        $this->say(sprintf(
            '%d photos checked%s: %d gone, %d could not be checked.',
            $this->state['checked'],
            $this->state['finished'] ? " by {$this->state['finished']}" : ' so far',
            count($gone),
            count($unknown),
        ));
        foreach (array_count_values($unknown) as $reason => $count) {
            $ids = array_slice(array_keys($unknown, $reason, true), 0, 20);
            $this->say("Not checked ($reason): $count, ids " . implode(', ', $ids) . ($count > 20 ? '…' : ''));
        }

        $pages = (int) ceil(count($gone) / self::PER_PAGE);
        $page = max(min($page, $pages), 1);
        $ids = array_slice($gone, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        foreach (Photo::query()->whereKey($ids)->orderBy('id')->get() as $photo) {
            $this->say(implode(' | ', [
                "GONE $photo->id",
                Str::limit(self::plain($photo->name), 60),
                Str::limit(self::plain($photo->author_name), 40),
                self::plain($photo->flickr_link),
            ]));
        }
        if ($pages > 1) {
            $this->say("Page $page of $pages, see the others with photos:gone --page=N");
        }
    }

    /** Without control characters, which a terminal would obey. */
    private static function plain(string $text): string
    {
        return Str::squish(preg_replace('/\p{C}+/u', ' ', $text));
    }

    /** Raw: names from outside may look like the console's own style tags. */
    private function say(string $line): void
    {
        $this->output->writeln($line, OutputInterface::OUTPUT_RAW);
    }

    private function blank(): array
    {
        return ['after' => 0, 'asked_twice' => 0, 'checked' => 0, 'gone' => [], 'unknown' => [], 'finished' => null];
    }

    private function load(): array
    {
        $state = File::exists($this->path()) ? json_decode(File::get($this->path()), true) : null;

        return is_array($state) ? $state + $this->blank() : $this->blank();
    }

    private function save(): void
    {
        File::ensureDirectoryExists(dirname($this->path()));
        File::replace($this->path(), json_encode($this->clear));
    }

    private function path(): string
    {
        return storage_path('app/photos-gone.json');
    }
}
