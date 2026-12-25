<?php

namespace App\Filament\App\Pages;

use App\Filament\App\Pages\Concerns\AnswersWithItsCode;
use Cmsmaxinc\FilamentErrorPages\Filament\Pages\PageNotFoundPage as BasePage;

/** The package's page, which answers 200, with its own code. App\Helpers\ErrorPage shows it at the missing address. */
class PageNotFoundPage extends BasePage
{
    use AnswersWithItsCode;
}
