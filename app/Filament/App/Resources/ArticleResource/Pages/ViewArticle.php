<?php

namespace App\Filament\App\Resources\ArticleResource\Pages;

use App\Filament\App\Resources\PhotoResource\Widgets\SpeciesPhotos;
use App\Filament\App\Resources\XArticleResource;
use App\Models\Article;
use App\Traits\HasLatestNewsFooter;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Attributes\Locked;

class ViewArticle extends ViewRecord
{
    use HasLatestNewsFooter {
        getFooterWidgets as getLatestNewsWidgets;
    }

    protected static string $resource = XArticleResource::class;

    /** Filament's own takes it from the address, where ?activeRelationManager[]=1 is a 500. */
    #[Locked]
    public ?string $activeRelationManager = null;

    /** A species page shows only the news about that species. */
    protected function getLatestNewsProperties(): array
    {
        $tagIds = $this->record->getSpeciesTagIds();

        return $tagIds === null ? [] : [
            'header' => 'Новини про цей вид',
            'tagIds' => $tagIds,
            'emptyHeading' => 'Новин про цей вид поки немає',
        ];
    }

    /** Photos of the species below its news. */
    protected function getFooterWidgets(): array
    {
        $photoIds = $this->record->getSpeciesPhotoIds();

        return [
            ...$this->getLatestNewsWidgets(),
            ...($photoIds === [] ? [] : [SpeciesPhotos::make(['photoIds' => $photoIds])]),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    public function mount(int|string|null $record = null): void
    {
        $this->record = $this->resolveRecord($record);
        $this->record->load('featuredChildren');
        $this->record->wireChildrenParent('featuredChildren');

        FilamentView::registerRenderHook(PanelsRenderHook::HEAD_START, fn(): string => seo($this->record));
    }

    protected function resolveRecord(int|string|null $key = null): Model
    {
        $frontpage = static::getModel()::query()->frontpage()->first();

        if (!$frontpage) {
            throw (new ModelNotFoundException)->setModel($this->getModel(), [$key]);
        }

        $chain = [];
        $parentId = $frontpage->id;
        for ($i = 1; $i <= Article::MAX_DEPTH; $i++) {
            $slug = request()->route('slug' . $i);
            if (empty($slug)) {
                break;
            }

            $model = static::getModel()::query()
                ->where('parent_id', $parentId)
                ->published()
                ->where('slug', $slug)
                ->first();

            if (!$model) {
                throw (new ModelNotFoundException)->setModel($this->getModel(), [$key]);
            }

            $chain[] = $model;
            $parentId = $model->id;
        }

        if (empty($chain)) {
            throw (new ModelNotFoundException)->setModel($this->getModel(), [$key]);
        }

        $chain[0]->setRelation('parent', $frontpage);
        for ($i = 1; $i < count($chain); $i++) {
            $chain[$i]->setRelation('parent', $chain[$i - 1]);
        }

        return end($chain);
    }

    public function getHeading(): string
    {
        return $this->record->title ?? parent::getHeading();
    }

    public function getBreadcrumbs(): array
    {
        $breadcrumbs = [url('/') => 'Головна'];

        $ancestors = $this->record->getAncestors();
        foreach ($ancestors as $ancestor) {
            if (!$ancestor->isFrontpage()) {
                $breadcrumbs[url($ancestor->getUrl())] = $ancestor->title;
            }
        }

        return $breadcrumbs;
    }

}
