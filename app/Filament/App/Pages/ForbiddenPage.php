<?php

namespace App\Filament\App\Pages;

use App\Filament\App\Pages\Concerns\AnswersWithItsCode;
use Cmsmaxinc\FilamentErrorPages\Filament\Pages\ForbiddenPage as BasePage;

/** As PageNotFoundPage, for 403. */
class ForbiddenPage extends BasePage
{
    use AnswersWithItsCode;
}
