<?php

namespace App\Filament\App\Resources\TagResource\Pages;

use App\Filament\App\Resources\Pages\PlainListRecords;
use App\Filament\App\Resources\TagResource;
use App\Filament\App\Resources\TagResource\Widgets\TagCloud;
use App\Helpers\Description;
use App\Models\Tag;
use App\Traits\HasCustomSEO;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;
use Throwable;

class ListTags extends PlainListRecords
{
    use HasCustomSEO;

    protected static string $resource = TagResource::class;

    protected ?string $heading = 'Теґ';

    #[Locked]
    public string $tagSlug;

    public function mount(): void
    {
        $this->tagSlug = request()->route('slug') ?? ''; // only from the path: request('slug') would take ?slug[]=1 first
        abort_if($this->tagSlug !== '' && Tag::where('slug', $this->tagSlug)->doesntExist(), 404);

        parent::mount(); // Call parent mount method if needed
    }

    protected function getTableQuery(): ?Builder
    {
        $slug = $this->tagSlug;
        $query = static::getResource()::getEloquentQuery();
        if ($slug) {
            $query->whereHas('tags', function ($query) use ($slug) {
                $query->where('slug', $slug);
            });
        }

        $this->registerSEO($query->count() <= 4);

        return $query;
    }

    /** The titles on this page of the list. */
    protected function getSEODescription(string $header): ?string
    {
        $titles = $this->getTableRecords()->pluck('title');

        return $titles->isEmpty() ? null : Description::fromParts([$header, ...$titles]);
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    public function getHeading(): string
    {
        try {
            return Tag::where('slug', $this->tagSlug)->firstOrFail()->name;
        } catch (Throwable) {
            return parent::getHeading();
        }
    }

    public function getBreadcrumbs(): array
    {
        return [static::getResource()::getUrl() => 'Теґи', ''];
    }

    protected function getFooterWidgets(): array
    {
        return [
            TagCloud::make([
                'relation' => 'news',
            ]),
        ];
    }

    public function getFooterWidgetsColumns(): int | array
    {
        return 1;
    }
}
