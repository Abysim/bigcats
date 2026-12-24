<?php

namespace App\Filament\App\Pages\Concerns;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;

trait AnswersWithItsCode
{
    public function render(): View
    {
        return parent::render()->response(function (Response $response): void {
            // Livewire follows App\Helpers\ErrorPage's redirect here, and opens the page only after a 200:
            // any other answer it shows in a window over the old page. The browser's own request then gets the code.
            if (! request()->hasHeader('X-Livewire')) {
                $response->setStatusCode((int) $this->getCode());
            }
        });
    }
}
