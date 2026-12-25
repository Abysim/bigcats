<?php

namespace App\Filament\App\Resources\Pages;

use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Table;
use Livewire\Attributes\Locked;

/**
 * For the public lists. Filament fills these properties of a list page from the address (#[Url]), and a value of
 * another type (?tableSearch[]=1) is a 500. The public tables have no search, sorting, filters, groups or tabs,
 * so here the address doesn't set them. A class and not a trait: a trait doesn't replace inherited properties.
 *
 * Without "all" among the numbers of records per page: with a thousand news it is a page of 15 MB. The number comes from
 * the browser, and Filament takes any, so it is checked here.
 */
abstract class PlainListRecords extends ListRecords
{
    private const PER_PAGE = [5, 10, 25, 50];

    private const PER_PAGE_DEFAULT = 10;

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

    protected function makeTable(): Table
    {
        return parent::makeTable()->paginated(self::PER_PAGE)->defaultPaginationPageOption(self::PER_PAGE_DEFAULT);
    }

    public function getTableRecordsPerPage(): int
    {
        return self::perPage($this->tableRecordsPerPage);
    }

    /** The visitor's last choice, or the default: Filament's own falls back to the first of the numbers. */
    public function getDefaultTableRecordsPerPageSelectOption(): int
    {
        return self::perPage(session()->get($this->getTablePerPageSessionKey()));
    }

    public function updatedTableRecordsPerPage(): void
    {
        $this->tableRecordsPerPage = $this->getTableRecordsPerPage(); // the list of numbers on the page shows this one

        parent::updatedTableRecordsPerPage();
    }

    private static function perPage(mixed $number): int
    {
        $number = filter_var($number, FILTER_VALIDATE_INT);

        return in_array($number, self::PER_PAGE, true) ? $number : self::PER_PAGE_DEFAULT;
    }
}
