<?php

namespace App\Traits;

use Filament\Pages\BasePage;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use RalphJSmit\Laravel\SEO\Support\SEOData;

/**
 * @method getHeading()
 */
trait HasCustomSEO
{
    protected static $hasRegistredSEO = false;

    protected function generateCanonicalUrl(): string
    {
        $canonicalUrl = url()->current();
        // False for anything but a whole number: ?page[]=2, ?page=abc.
        $page = filter_var(request()->query('page'), FILTER_VALIDATE_INT);
        if ($page > 1) {
            $canonicalUrl .= '?page=' . $page;
        }
        return $canonicalUrl;
    }

    /** What the page itself shows; null leaves the site's general description (config/seo.php). */
    protected function getSEODescription(string $header): ?string
    {
        return null;
    }

    protected function registerSeoRenderHook(string $header, string $canonicalUrl, bool $noIndex = false): void
    {
        FilamentView::registerRenderHook(PanelsRenderHook::HEAD_START, fn(): string => seo(new SEOData(
            title: $header . ' | ' . config('app.name'),
            description: $this->getSEODescription($header),
            url: $canonicalUrl,
            robots: $noIndex ? 'noindex' : null,
            canonical_url: $canonicalUrl,
            openGraphTitle: $header,
        )));
    }

    public function registerSEO($noIndex = false): void
    {
        if (static::$hasRegistredSEO) {
            return;
        }
        static::$hasRegistredSEO = true;

        $canonicalUrl = $this->generateCanonicalUrl();
        $header = BasePage::getHeading() == $this->getHeading()
            ? BasePage::getHeading()
            : BasePage::getHeading() . ': ' . $this->getHeading();
        if ($canonicalUrl === url('/') && ($homepageTitle = config('seo.title.homepage_title'))) {
            $header = $homepageTitle;
        }

        $this->registerSeoRenderHook($header, $canonicalUrl, $noIndex);
    }
}
