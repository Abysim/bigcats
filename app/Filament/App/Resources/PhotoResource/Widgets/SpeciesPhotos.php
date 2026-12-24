<?php

namespace App\Filament\App\Resources\PhotoResource\Widgets;

use App\Models\Photo;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Livewire\Attributes\Locked;

/** Photos of a species beside its article. As in the photo gallery, each leads to its page on Flickr. */
class SpeciesPhotos extends BaseWidget
{
    #[Locked]
    public array $photoIds = [];

    protected int | string | array $columnSpan = 'full';

    protected static bool $isLazy = false;

    public function table(Table $table): Table
    {
        return $table
            ->query(
                Photo::query()
                    ->whereKey($this->photoIds)
                    ->where('is_published', true)
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
            )
            ->heading('Фото цього виду')
            ->columns([
                Stack::make([
                    ImageColumn::make('thumbnail_url')
                        ->width('100%')
                        ->height('auto')
                        ->extraImgAttributes(fn (Photo $record): array => [
                            'alt' => $record->name,
                            'title' => $record->name . ' 📷 ' . $record->author_name,
                            'loading' => 'lazy',
                            // Keeps the photo's place until it loads.
                            'style' => "aspect-ratio: $record->thumbnail_width / $record->thumbnail_height",
                        ]),
                    TextColumn::make('author_name')
                        ->formatStateUsing(fn (string $state): string => '📷 ' . $state),
                ]),
            ])
            ->contentGrid([
                'default' => 2,
                'md' => 3,
                'lg' => 1, // the right column
            ])
            ->paginated(false)
            ->recordUrl(fn (Photo $record): string => $record->flickr_link, shouldOpenInNewTab: true);
    }
}
