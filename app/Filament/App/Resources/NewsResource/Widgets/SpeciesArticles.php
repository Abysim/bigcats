<?php

namespace App\Filament\App\Resources\NewsResource\Widgets;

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
        // One species takes the whole width, more go in pairs where they fit, so a long list doesn't push the news far down.
        $columns = min(2, max(1, count($this->articleIds)));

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
                        ->width('100%')
                        ->height('auto')
                        ->extraImgAttributes(fn (Article $record): array => [
                            'alt' => $record->title,
                            // The pictures' proportions differ. Inline, so it doesn't need a class in the built CSS.
                            'style' => 'aspect-ratio: 3 / 2',
                        ]),
                    TextColumn::make('title'),
                ]),
            ])
            ->contentGrid([
                'default' => $columns,
                'md' => 3, // under the news text, the size of the LatestNews pictures below
                'lg' => 1, // the right column, too narrow for pairs until xl
                'xl' => $columns,
            ])
            ->paginated(false)
            ->recordUrl(fn (Article $record): string => $record->getUrl());
    }
}
