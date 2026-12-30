# TODO

Solo task list for the BigCats project. Newest items at the top of each section.

## Now
<!-- Things actively being worked on -->

## Next
<!-- Up next, in rough priority order -->

- Audit **all** species articles (existing and new) and add informational images where useful — e.g. species population/range maps

## Someday
<!-- Ideas, nice-to-haves, no commitment -->

- Library section: catalogue of books about big cats
- Movies section: catalogue of films, TV shows, and documentaries featuring big cats

## Done
<!-- Completed items, most recent first. Trim periodically. -->

- **Log:** entries are about 10 times shorter (one line and the calls that matter instead of whole traces), the limit on repeated errors works also when the database is down, rejected `/mcp` tokens are limited too, and the sign-in form takes only its own request from a guest
- **Bug:** captions and titles with quotes or signs like `<` and `&` are shown exactly as written in the photos' descriptions (`alt`, `title`), on the site and in the admin panel
- **Log:** a request to the API without a token gets a 401 and is not logged as an error; the same error is written at most 10 times an hour, long messages are cut, and with `LOG_CHANNEL=daily` in `.env` the log is a file a day, kept for 14 days
- **Bug:** a title without letters or digits gets an address too, a text longer than its column is refused with the reason, before its photo is saved, and a fault in the sitemap no longer stops a news item from getting its tags
- **Bug:** the search in the admin's table of news answered 500 to any text; it works now, by title, source and tag
- **Speed:** limits on what one visitor's request to a page may ask for, far above what the pages send (`LivewireLimits`): only the methods the public pages use, and only so many of them at once; the search takes the first 10 words. Signed-in users have no limits
- **Speed:** the lists of news and of a tag's news show at most 50 records at once. "Всі" is gone from the choice (5, 10, 25, 50), and the number is checked on the server too: all 1081 news made a page of 15 MB, about 6 seconds of work
- **Bug/SEO:** a missing page answers 404 at its own address, with the same error page; before, it redirected to `/404`, which answered 200. That goes also for tags that don't exist and for dates that can't be (`/news/2026/13`, `/news/2026/2`), which showed an empty list. The admin panel keeps its redirect
- **Bug:** on the 29th to the 31st the lists of news of a month could name the wrong one (February as March)
- **Bug:** odd addresses answered 500: text or a wrong number for a month or a day (`/news/2026/ab`), arrays in the query (`?page[]=2`, `?year[]=1`, `?tableSearch[]=1`, `?activeRelationManager[]=1`), Filament's download links without a login. Dates and slugs now come only from the path, the public lists ignore the table parameters, and the canonical address takes only a whole page number
- Photo gallery (`/photos`): a photo that does not load, mostly one gone from Flickr, is left out and the others close the gap, both among the first photos and among those loaded on scroll. The species galleries already did this. After 144 failures in a row (Flickr out of reach) the rest keep their places, so that the page does not load batch after batch by itself. The number of columns now follows the width when a phone is turned or a window is resized
- `php artisan photos:gone` (also in the MCP artisan tool): asks Flickr about every published gallery photo and lists those that are gone, with links; changes no photo. Slow on purpose (about an hour), goes on from where it stopped, and counts a photo as gone only on a clear answer
- "Фото цього виду" gallery below the news on root species article pages: published photos with the species' tags (the same tags as the news widget's), each with its author and a link to Flickr. As many photos as fit beside the text (2-24), counted by their heights; a photo that does not load is hidden; the choice changes once a day. Photos also tagged with another species' article (a caracal tagged as a lynx) are used only when the others are too few. The widgets in the right column now stand one under another, without the spare height between them
- Locked the properties of the public pages and widgets; `WidgetPropertiesTest` checks that new ones are locked too
- **Bug:** a tag that was only on unpublished news showed in the tag cloud, and unpublished news counted in the tags' sizes and for the sitemap. The cloud, the "Теґи" description and the sitemap now take `Tag::published()`: tags with published news only
- **SEO:** each page's description comes from its own text and fits 110-160 characters (Ahrefs audit 23.12: too long on 852 pages, too short on 174). News and articles end on a whole sentence or word, without glued paragraphs; news, date and tag lists give the titles on them instead of one phrase for all; the home page and "Теґи" name the species and tags. The photo gallery keeps the general phrase: it has no text of its own
- **SEO/speed:** every photo is shown in a copy sized for its place (Ahrefs audit: oversized images): news lists 480 px, the news widget 640, cards 960, the main photo and photos in the text 1200 with 640 and 1600 for phones and dense screens, link previews and the feed 1200 px. JPEG at quality 80; originals untouched, light ones and GIFs shown as they are; `php artisan thumbnails:make` makes all copies at once
- **Bug:** the "Головна" menu with the species did not open on hover: `public_html/build` was older than the articles code, so its styles never reached the site (nor those for videos in news and for the article cards). Rebuilt it; the menu also opens by keyboard, stays open on the way from the link to the list, and does not stay open after a Ctrl+click or a right click. `BuildManifestTest` now fails when the build lacks the theme's own styles, and the deploy's warning watches `app/Filament/` too
- "Види" widget above the news widget on news pages: a picture and a link to the root article of each species the news is tagged with (white lion leads to lion); not shown when no species has a published article. The pictures are small copies (960 px, about 0.1 MB instead of up to 1.4 MB), made on the first request
- News widget on root species article pages shows only that species' news: tags matched by the article's slug = the species tag's slug, with its child tags (white lion under lion). Other pages keep all news
- **SEO:** two `<title>` tags on every public page (Ahrefs audit 16.12: "Multiple title tags") — the SEO package's title at `HEAD_START` plus Filament's own ("Перегляд …", "Головна" on articles). Forked Filament's base layout to print its title only when the SEO tags have none; `PageTitleTest` checks one title per page, `FilamentLayoutOverrideTest` keeps the fork in step with the vendor file
- Upgraded to Laravel 12 (12.77) and laravel/mcp 1.4 to close the composer audit advisories (36 -> 0); Filament 3.3, Livewire and the built assets unchanged; smoke tests for the public pages, admin and sitemap
- **Security:** closed Laravel 12's signed `GET`/`PUT /storage/{path}` routes for the `local` disk (`serve` => false): nothing used them, and the upload one relied only on `APP_KEY`
- Published 6 remaining big cat species articles with CC photos, captions, and summaries: snow leopard, puma, ocelot, serval, caracal, clouded leopard
  - Sourced CC-licensed Flickr photos (landscape, full-body, adult, natural settings, no man-made objects) — mostly Tambako The Jaguar; puma uses wild trail-cam shots from Santa Monica Mountains NRA
  - Photos uploaded to API project prod (`~/api/storage/app/public/news/`), `media`/`filename` set on `news` rows (direct `_k` 2048px Flickr URLs)
  - Per-article: species-led `image_caption` with CC attribution + `resume` summary matching the existing 5 articles' style
  - **Note:** melanism/leucism angle not achievable — no CC-licensed melanistic/leucistic photos exist on Flickr for these species (all "All Rights Reserved")
- **Bug:** YouTube videos not displaying on news article pages — fixed embed rendering (override Filament's HTML sanitizer to allow iframes from YouTube/Vimeo/Dailymotion; CSS to keep wrapper full-width inside Filament's `inline-flex` text-entry container)
