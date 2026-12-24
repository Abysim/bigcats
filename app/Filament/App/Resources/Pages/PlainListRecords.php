<?php

namespace App\Filament\App\Resources\Pages;

use Filament\Resources\Pages\ListRecords;
use Livewire\Attributes\Locked;

/**
 * For the public lists. Filament fills these properties of a list page from the address (#[Url]), and a value of
 * another type (?tableSearch[]=1) is a 500. The public tables have no search, sorting, filters, groups or tabs,
 * so here the address doesn't set them. A class and not a trait: a trait doesn't replace inherited properties.
 */
abstract class PlainListRecords extends ListRecords
{
    #[Locked]
    public bool $isTableReordering = false;

    #[Locked]
    public ?array $tableFilters = null;

    #[Locked]
    public ?string $tableGrouping = null;

    #[Locked]
    public ?string $tableGroupingDirection = null;

    #[Locked]
    public $tableSearch = '';

    #[Locked]
    public ?string $tableSortColumn = null;

    #[Locked]
    public ?string $tableSortDirection = null;

    #[Locked]
    public ?string $activeTab = null;
}
