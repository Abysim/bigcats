<?php

namespace App\Filament\App\Resources\NewsResource\Pages;

use App\Filament\App\Resources\NewsResource;
use App\Filament\App\Resources\Pages\PlainListRecords;
use App\Filament\App\Resources\TagResource\Widgets\TagCloud;
use App\Helpers\Description;
use App\Traits\HasCustomSEO;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;

class ListNews extends PlainListRecords
{
    use HasCustomSEO;

    protected static string $resource = NewsResource::class;

    #[Locked]
    public string $yearSlug;

    #[Locked]
    public string $monthSlug;

    #[Locked]
    public string $daySlug;

    public function mount(): void
    {
        // Only from the path: request('year') would take ?year[]=1 first.
        $this->yearSlug = request()->route('year') ?? '';
        $this->monthSlug = request()->route('month') ?? '';
        $this->daySlug = request()->route('day') ?? '';
        abort_unless($this->isDate(), 404);

        parent::mount(); // Call parent mount method if needed

        FilamentView::registerRenderHook(
            PanelsRenderHook::HEAD_START,
            fn() => '<link rel="alternate" type="application/rss+xml" title="Новини" href="' . asset('news.xml') . '">'
        );
    }

    /** Whether there can be news for it: a year, a month or a day written as in the news' addresses (2026/02/09). */
    private function isDate(): bool
    {
        return $this->yearSlug === '' || (
            preg_match('~^\d{4}(/\d\d){0,2}\z~', rtrim("$this->yearSlug/$this->monthSlug/$this->daySlug", '/'))
            && checkdate((int) ($this->monthSlug ?: 1), (int) ($this->daySlug ?: 1), (int) $this->yearSlug)
        );
    }

    protected function getTableQuery(): ?Builder
    {
        $year = $this->yearSlug;
        $month = $this->monthSlug;
        $day = $this->daySlug;

        $query = static::getResource()::getEloquentQuery();
        if ($year || $month || $day) {
            $query->whereHas('tags', function ($query) use ($year, $month, $day) {
                if ($year) {
                    $query->where('year', $year);
                }
                if ($month) {
                    $query->where('month', $month);
                }
                if ($day) {
                    $query->where('day', $day);
                }
            });
        }

        $this->registerSEO($query->count() <= 4);

        return $query;
    }

    public function getHeading(): string
    {
        $result = '';
        if ($this->yearSlug) {
            $result .= $this->yearSlug;
        }
        if ($this->monthSlug) {
            // Without the "!" the day is today's, and on the 31st February is March.
            $result = Carbon::createFromFormat('!m', $this->monthSlug)->translatedFormat('F') . ' ' . $result;
        }
        if ($this->daySlug) {
            $result = Carbon::createFromFormat(
                'd-m-Y', $this->daySlug . '-' . $this->monthSlug . '-' . $this->yearSlug
            )->translatedFormat('j F Y');
        }
        if (empty($result)) {
            return parent::getHeading();
        }

        return $result;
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

    public function getBreadcrumbs(): array
    {
        if ($this->yearSlug || $this->monthSlug || $this->daySlug) {
            $resource = static::getResource();
            $link = $resource::getUrl();
            $breadcrumbs = [
                $link => $resource::getBreadcrumb(),
            ];

            if ($this->monthSlug) {
                $breadcrumbs[$link . '/' . $this->yearSlug] = $this->yearSlug;
            }
            if ($this->daySlug) {
                $breadcrumbs[$link . '/' . $this->yearSlug . '/' . $this->monthSlug] =
                    Carbon::createFromFormat('d-m', '01-' . $this->monthSlug)->translatedFormat('F');
            }
            $breadcrumbs[] = '';

            return $breadcrumbs;
        }

        return [];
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
