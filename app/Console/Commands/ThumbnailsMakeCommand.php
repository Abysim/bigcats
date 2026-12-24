<?php

namespace App\Console\Commands;

use App\Helpers\ContentImages;
use App\Helpers\Thumbnail;
use App\Models\Article;
use App\Models\News;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class ThumbnailsMakeCommand extends Command
{
    protected $signature = 'thumbnails:make';

    protected $description = "Make the copies of the published news and articles' photos that the pages would make on visits.";

    public function handle(): void
    {
        $before = $this->copies();
        $photos = 0;

        Thumbnail::unhurried(function () use (&$photos) {
            foreach ([Article::class => Thumbnail::CARD, News::class => Thumbnail::WIDGET] as $model => $small) {
                // The newest first: they are what visitors open most.
                foreach ($model::query()->where('is_published', true)->select(['id', 'image', 'content'])->lazyByIdDesc(100) as $record) {
                    if (filled($record->image)) {
                        Thumbnail::path($record->image, Thumbnail::LIST);
                        Thumbnail::path($record->image, $small);
                        Thumbnail::preview($record->image);
                        Thumbnail::mainAttributes($record->image);
                        $photos++;
                    }
                    ContentImages::shrink((string) $record->content);
                    $photos += count(ContentImages::paths((string) $record->content));
                }
            }
        });

        $after = $this->copies();
        $this->info(sprintf(
            '%d photos looked at, %d copies made, %d in all (%.1f MB).',
            $photos,
            count($after) - count($before),
            count($after),
            array_sum($after) / 1024 / 1024,
        ));
    }

    /** @return int[] the sizes of the copies by path */
    private function copies(): array
    {
        $disk = Storage::disk('public');

        return collect($disk->files(Thumbnail::DIRECTORY))->mapWithKeys(fn (string $path): array => [$path => $disk->size($path)])->all();
    }
}
