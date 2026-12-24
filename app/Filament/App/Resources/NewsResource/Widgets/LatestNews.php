<?php

namespace App\Filament\App\Resources\NewsResource\Widgets;

use App\Filament\App\Resources\NewsResource;
use App\Helpers\Thumbnail;
use App\Models\News;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;

class LatestNews extends BaseWidget
{
    #[Locked]
    public ?string $header = 'Останні новини';

    #[Locked]
    public int $count = 10;

    /** Only news with at least one of these tags; null shows all news. */
    #[Locked]
    public ?array $tagIds = null;

    #[Locked]
    public ?string $emptyHeading = null;

    #[Locked]
    public array $grid = [
        'default' => 2,
        'md' => 3,
        'lg' => 1,
    ];

    protected int | string | array $columnSpan = 'full';

    protected static bool $isLazy = false;

    public function table(Table $table): Table
    {
        return $table
            ->query(
                News::query()
                    ->where('is_published', true)
                    ->when(
                        $this->tagIds !== null,
                        fn (Builder $query): Builder => $query->whereHas(
                            'tags',
                            fn (Builder $query): Builder => $query->whereIn('tags.id', $this->tagIds)
                        )
                    )
                    ->orderBy('date', 'desc')
                    ->orderBy('updated_at', 'desc')
                    ->limit($this->count)
            )
            ->heading($this->header)
            ->emptyStateHeading($this->emptyHeading)
            ->columns([
                Stack::make([
                    ImageColumn::make('image')
                        ->getStateUsing(fn (News $record): ?string => Thumbnail::path($record->image, Thumbnail::WIDGET))
                        ->width('100%')
                        ->height('auto')
                        ->extraImgAttributes(fn (News $record): array => ['alt' => addslashes($record->image_caption)]),
                    TextColumn::make('title')
                        ->formatStateUsing(
                            fn (News $record, string $state): string => $record->date->format('d.m.Y') . ': ' . $state
                        ),
                ]),
            ])
            ->contentGrid($this->grid)
            ->paginated(false)
            ->recordUrl(
                fn (News $record): string => NewsResource::getUrl('view', [
                    'year' => $record->year,
                    'month' => $record->month,
                    'day' => $record->day,
                    'record' => $record->slug,
                ]),
            );
    }
}
