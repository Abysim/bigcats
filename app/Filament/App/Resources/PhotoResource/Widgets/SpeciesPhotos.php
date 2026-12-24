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

    /** A photo that does not load goes with its frame, and the last one with the whole widget. */
    private const HIDE_BROKEN = "this.closest('.fi-ta-record').hidden = true;"
        . "const widget = this.closest('.fi-wi-widget');"
        . "widget.hidden = !widget.querySelector('.fi-ta-record:not([hidden])')";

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
                        // Not 100%: Filament's wrapper is as wide as the photo, so that is nothing until it loads. This is
                        // wider than any column here, and max-width brings it down to the column.
                        ->width('640px')
                        ->height('auto')
                        ->extraImgAttributes(fn (Photo $record): array => [
                            'alt' => $record->name,
                            'title' => $record->name . ' 📷 ' . $record->author_name,
                            'loading' => 'lazy',
                            'onerror' => self::HIDE_BROKEN,
                            // With the width, keeps the photo's place until it loads.
                            'style' => "max-width: 100%; aspect-ratio: $record->thumbnail_width / $record->thumbnail_height",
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
