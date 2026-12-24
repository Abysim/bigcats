<?php

namespace App\Filament\App\Resources\NewsResource\Widgets;

use App\Helpers\Thumbnail;
use App\Models\Article;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Livewire\Attributes\Locked;

/** The species a news item is about: a picture and a link to each one's article. */
class SpeciesArticles extends BaseWidget
{
    #[Locked]
    public array $articleIds = [];

    protected int | string | array $columnSpan = 'full';

    protected static bool $isLazy = false;

    public function table(Table $table): Table
    {
        $count = count($this->articleIds);

        return $table
            ->query(
                Article::query()
                    ->whereKey($this->articleIds)
                    ->with('parent')
                    ->orderBy('title')
            )
            ->heading('Види')
            ->columns([
                Stack::make([
                    ImageColumn::make('image')
                        ->getStateUsing(fn (Article $record): ?string => Thumbnail::path($record->image, Thumbnail::CARD))
                        ->width('100%')
                        ->height('auto')
                        ->extraImgAttributes(fn (Article $record): array => [
                            'alt' => $record->title,
                            'loading' => 'lazy',
                            // The pictures' proportions differ. Inline, so it doesn't need a class in the built CSS.
                            'style' => 'aspect-ratio: 3 / 2',
                        ]),
                    TextColumn::make('title'),
                ]),
            ])
            ->contentGrid([
                'default' => $count > 1 ? 2 : 1,
                'md' => 3, // under the news text, the size of the LatestNews pictures below
                'lg' => 1, // the right column, too narrow for pairs
                'xl' => $count > 2 ? 2 : 1, // small pairs only for a list that would push the news far down
            ])
            ->paginated(false)
            ->recordUrl(fn (Article $record): string => $record->getUrl());
    }
}
