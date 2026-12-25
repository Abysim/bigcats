<?php

namespace App\Filament\App\Resources\NewsResource\Pages;

use App\Filament\App\Resources\NewsResource;
use App\Filament\App\Resources\NewsResource\Widgets\SpeciesArticles;
use App\Traits\HasLatestNewsFooter;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;

class ViewNews extends ViewRecord
{
    use HasLatestNewsFooter {
        getFooterWidgets as getLatestNewsWidgets;
    }

    protected static string $resource = NewsResource::class;

    /** Filament's own takes it from the address, where ?activeRelationManager[]=1 is a 500. */
    #[Locked]
    public ?string $activeRelationManager = null;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()
                ->visible(fn () => Filament::auth()->check())
                ->url(fn ($record) => route('filament.admin.resources.news.edit', $record)),
        ];
    }

    /** The species of this news above the latest news. */
    protected function getFooterWidgets(): array
    {
        $articleIds = $this->record->getSpeciesArticleIds();

        return [
            ...($articleIds === [] ? [] : [SpeciesArticles::make(['articleIds' => $articleIds])]),
            ...$this->getLatestNewsWidgets(),
        ];
    }

    public function getHeading(): string
    {
        return $this->getRecordTitle();
    }

    public function mount(int | string $record): void
    {
        $this->record = $this->resolveRecord($record);

        $os = '';
        if (!empty($this->record->source_url)) {
            $os = '<meta name="original-source" content="' . e($this->record->source_url) . '" />';
        }
        FilamentView::registerRenderHook(PanelsRenderHook::HEAD_START, fn(): string => seo($this->record) . $os);
    }

    protected function resolveRecord(int | string $key): Model
    {
        return static::getModel()::query()
            ->where('year', request()->route('year'))
            ->where('month', request()->route('month'))
            ->where('day', request()->route('day'))
            ->where('slug', $key)
            ->where('is_published', true)
            ->firstOrFail();
    }

    public function getBreadcrumbs(): array
    {
        $resource = static::getResource();
        $link = $resource::getUrl();
        $breadcrumbs = [
            $link => $resource::getBreadcrumb(),
        ];

        // From the news, not from the address: a Livewire request has another one.
        ['year' => $year, 'month' => $month, 'day' => $day] = $this->record;
        $breadcrumbs["$link/$year"] = $year;
        $breadcrumbs["$link/$year/$month"] = Carbon::createFromFormat('d-m', "01-$month")->translatedFormat('F');
        $breadcrumbs["$link/$year/$month/$day"] = $day;
        $breadcrumbs[] = '';

        return $breadcrumbs;
    }

}
