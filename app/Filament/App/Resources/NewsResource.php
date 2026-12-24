<?php

namespace App\Filament\App\Resources;

use App\Filament\App\Resources\NewsResource\Pages;
use App\Helpers\ContentImages;
use App\Helpers\SourceLink;
use App\Helpers\Thumbnail;
use App\Models\News;
use Filament\Infolists;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry\TextEntrySize;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextColumn\TextColumnSize;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class NewsResource extends Resource
{
    protected static ?int $navigationSort = 1;

    protected static ?string $model = News::class;

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?string $modelLabel = 'новина';

    protected static ?string $pluralModelLabel = 'новини';

    protected static ?string $navigationIcon = 'heroicon-o-newspaper';

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Split::make([
                    ImageColumn::make('image')
                        ->getStateUsing(fn (News $record): ?string => Thumbnail::path($record->image, Thumbnail::LIST))
                        ->width(160)
                        ->height(120)
                        ->extraImgAttributes(fn (News $record): array => ['alt' => addslashes($record->image_caption)])
                        ->alignCenter()
                        ->grow(false),
                    Stack::make([
                        Split::make([
                            TextColumn::make('date')
                                ->size(TextColumnSize::Medium)
                                ->date('d.m.Y')
                                ->grow(false),
                            TextColumn::make('title')
                                ->size(TextColumnSize::Medium)
                                ->weight(FontWeight::Bold)
                        ]),
                        TextColumn::make('content')
                            ->formatStateUsing(fn($state) => html_entity_decode(Str::of($state)->stripTags()->words(64))),
                    ]),
                ])
                ->from('sm'),
            ])
            ->recordUrl(
                fn (News $record): string => self::getUrl('view', [
                    'year' => $record->year,
                    'month' => $record->month,
                    'day' => $record->day,
                    'record' => $record->slug,
                ]),
            )
            ->filters([
                //
            ])
            ->actions([
                //
            ])
            ->bulkActions([
                //
            ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Section::make()
                    ->schema([
                        Infolists\Components\Split::make([
                            Infolists\Components\TextEntry::make('date')
                                ->dateTime('j F Y')
                                ->label('Дата:')
                                ->grow(false)
                                ->inlineLabel(),
                            Infolists\Components\Split::make([]),
                            Infolists\Components\TextEntry::make('source_name')
                                ->formatStateUsing(fn (string $state, News $record): HtmlString => SourceLink::format($state, $record->source_url))
                                ->grow(false)
                                ->label('Джерело:')
                                ->inlineLabel(),
                        ]),
                        Infolists\Components\ImageEntry::make('image')
                            ->getStateUsing(fn (News $record): ?string => Thumbnail::path($record->image, Thumbnail::MAIN))
                            ->extraImgAttributes(fn (News $record): array => [
                                'alt' => addslashes($record->image_caption),
                                ...Thumbnail::mainAttributes($record->image),
                            ])
                            ->width('100%')
                            ->height('auto')
                            ->hiddenLabel(),
                        Infolists\Components\TextEntry::make('content')
                            ->formatStateUsing(fn (string $state): HtmlString => new HtmlString(ContentImages::shrink($state)))
                            ->size(TextEntrySize::Medium)
                            ->prose()
                            ->hiddenLabel(),
                        Infolists\Components\Split::make([
                            Infolists\Components\TextEntry::make('tags')
                                ->label('Теґи:')
                                ->grow(false)
                                ->inlineLabel()
                                ->formatStateUsing(function (News $record): HtmlString {
                                    $tagLinks = [];
                                    foreach ($record->tags as $tag) {
                                        $tagLinks[] = '<a rel="tag" href="' . e(TagResource::getUrl('view', ['slug' => $tag->slug])) . '">' . e($tag->name) . '</a>';
                                    }
                                    return new HtmlString(implode(', ', $tagLinks));
                                }),
                            Infolists\Components\Split::make([]),
                        ]),
                    ])
                    ->columns(1)
            ])
            ->columns(1);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListNews::route('/'),
            'year' => Pages\ListNews::route('/{year}'),
            'month' => Pages\ListNews::route('/{year}/{month}'),
            'day' => Pages\ListNews::route('/{year}/{month}/{day}'),
            'view' => Pages\ViewNews::route('/{year}/{month}/{day}/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('is_published', true)->orderBy('date', 'desc')->orderBy('updated_at', 'desc');
    }

    public static function getGlobalSearchResultUrl(Model $record): string
    {
        return self::getUrl('view', [
            'year' => $record->year,
            'month' => $record->month,
            'day' => $record->day,
            'record' => $record->slug,
        ]);
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['date', 'title', 'content', 'image_caption', 'source_name', 'tags.name'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string|Htmlable
    {
        return $record->date->format('d.m.Y:') . ' ' . $record->title;
    }
}
