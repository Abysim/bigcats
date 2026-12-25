<?php

namespace App\Filament\App;

use Filament\GlobalSearch\DefaultGlobalSearchProvider;
use Filament\GlobalSearch\GlobalSearchResults;

/** Searches by the first words only: each word adds its own conditions to the query. */
class ShortGlobalSearchProvider extends DefaultGlobalSearchProvider
{
    private const CHARACTERS = 200;

    private const WORDS = 10;

    public function getResults(string $query): ?GlobalSearchResults
    {
        $words = preg_split('/\s+/u', mb_substr(trim($query), 0, self::CHARACTERS), self::WORDS + 1, PREG_SPLIT_NO_EMPTY);

        return parent::getResults(implode(' ', array_slice($words, 0, self::WORDS)));
    }
}
