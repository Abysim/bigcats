# Project: BigCats (Laravel 12 — Public Website)

## CRITICAL: Production Safety
- **This is a live public website visited by many users. There is no staging environment.**
- **NEVER deploy changes without explicit user approval.** Do not run artisan commands on production, push code, or trigger deployments unless the user directly asks.
- **NEVER modify the database** (migrations, tinker queries, raw SQL) without explicit user approval — the DB is shared with the API project and serves live traffic.
- **NEVER use destructive git commands** (`git checkout <file>`, `git restore`, `git reset --hard`, `git stash`) — these destroy uncommitted changes. Use surgical edits to revert specific changes.

## Overview
Public-facing Laravel 12 website for big cats content. Hosted on the same server as the `../api` project (separate databases, shared hosting).

## Tech Stack
- **Framework**: Laravel 12
- **Language**: PHP 8.4 (both local and production)
- **`p`** = `/usr/local/bin/p` (PHP 8.4 binary, NOT an alias). **ALWAYS use `p` locally, NEVER `php`** — system `php` is 7.2 and will break Laravel. Other projects depend on system PHP staying at 7.2
- **`c`** = `/usr/local/bin/c` (Composer binary)
- **Frontend build**: `npm run build` (Vite) — required after changing JS/CSS assets
- **Admin**: Filament
- **Local dev**: `/DATA/xampp/htdocs/bigcats`
- **Local start/stop**: `bigcats start` / `bigcats stop` / `bigcats status` (manages both MySQL and dev server on port 8000)
- **Dev server only**: `systemctl --user start/stop/status bigcats`
- **MariaDB only**: `pkexec systemctl start/stop mariadb` (disabled on boot)

## Shared Infrastructure with API Project
- **Same production server** (`bigcats` SSH host), same MySQL server but **separate databases**
- **API project location**: `../api` (sibling directory) — contains news processing, AI pipelines, queue workers
- **This project** is the public frontend; the API project handles backend processing

## Running Commands on Production via SSH
- **PHP**: `ssh bigcats "php artisan <command>"` — default `php` is alt-php84 with working nd_pdo_mysql driver
- **Composer**: `ssh bigcats "php /opt/cpanel/ea-wappspector/composer.phar <command>"`
- **Server path**: `~` (home directory `/home/bigcatso/`) — do NOT use `~/bigcats`, it does not exist

## MCP server
- `/mcp` (`routes/ai.php`, `App\Mcp\Servers\SiteServer`, tools in `App\Mcp\Tools`) — laravel/mcp behind `throttle:120,1` and `api.token:mcp` (bearer `MCP_API_TOKEN`). Claude can't connect here directly (the host firewall drops claude.ai's OAuth requests): the connector is the same as the API's, `https://bot.abysim.com/mcp`: the gateway in the telegram-bot repo (`mcp-gateway/`, `servers.php`) does the OAuth, lists the API's and the site's tools together and forwards the site's calls here with the token. The site's own tools are named `site_*` so the gateway routes them by name; `deploy`, `logs` and `artisan` share their names with the API's, and the gateway lists each once with a required `project` argument (`api` or `site`) that it routes by and strips, so keep their arguments compatible with the API's. The gateway's upstream must be exactly `APP_URL` + `/mcp` over https: `HttpRedirectMiddleware` answers any other host with a 301. laravel/mcp 1.x handles every request on its own (no sessions): the gateway's requests carry no `io.modelcontextprotocol/*` `_meta`, so they count as legacy (protocol 2025-03-26 to 2025-11-25) and need no `Mcp-*` headers; a 2026-07-28 request must send `MCP-Protocol-Version`, `Mcp-Method` (and `Mcp-Name` for tools/call) matching its body, or gets 400.
- Tools: `site_admin_list`, `site_admin_get`, `site_admin_save`, `site_admin_delete` (the Filament admin resources' lists, Edit pages, Create/Edit save, table toggles and Delete, through `App\Mcp\AdminRecords`, which holds the forms' fields and rules: change it with the resources), `logs`, `artisan` (sitemap:generate, thumbnails:make, photos:gone and cache commands, in the background, output in `storage/app/mcp-artisan/`; `--env` is refused). `site_admin_save` cleans news and article content with `Str::sanitizeHtml()` (the `HtmlSanitizerInterface` binding) and takes only http(s) for `source_url`; the news source link renders through `App\Helpers\SourceLink`, which escapes it., `deploy`. Writes log a `mcp <tool>:` line in the Laravel log. Log lines and command output go through `App\Mcp\Secrets::scrub()` and come back in `untrusted_*` fields.
- Revoke access: change `MCP_API_TOKEN` here and in the gateway's `~/web/bot.abysim.com/private/mcp_config.php`, then `config:cache`.

## Testing
- **Run tests locally**: `p vendor/bin/phpunit --no-coverage`
- **MariaDB must be running** — `bigcats start` before running tests (MariaDB is disabled on boot)
- **Test settings**: `phpunit.xml` pins a placeholder `APP_KEY` (all zeros) and the `bigcats_test` database; the rest comes from `.env.testing`. That file is not tracked: `tests/bootstrap.php` creates it from `.env.testing.example` on the first run — put the user and password of the local test database in it. The tests refuse to run on any other database (`Tests\TestCase`), because they empty the one they run on.

## Environment Files
- **`.env`** — local development config (XAMPP). **NEVER deploy this to production.**
- **`.env.production`** — production config. When deploying, this file is deployed as `.env` on the server.
- **`.env.testing`** — local test settings, created from `.env.testing.example`. Not tracked.
- **`.env.example`**, **`.env.testing.example`** — templates, the only env files in git (`.gitignore` excludes the rest)
- **NEVER commit a real key, token or password**, and never copy a value from `.env`, `.env.production` or `.env.testing` into a tracked file: the repository is public, and so is its whole history. Two tests guard it: `tests/Unit/TrackedSecretsTest.php` fails when a file that git tracks or would add holds a key, token or password from this machine's env files, and `tests/Unit/TestSettingsTest.php` keeps `phpunit.xml` and the test template to placeholders. The `APP_KEY` that `.env.testing` held while it was tracked is public: no environment may use it.

## Deployment
- **Server-side deploy from GitHub** (`php artisan deploy`, MCP tool `deploy`, `App\Services\Deploy\Deployer`, config `config/deploy.php`, a port of the API project's): the server fetches `master` from the public repo itself (the host firewall bans clients that call it often, so no GitHub Action pushes), fast-forwards the checkout in `~`, runs `composer install --no-dev` only when composer.json/lock changed, `migrate --force` only with `--migrate`, then `filament:assets` and `config:cache`. It runs them with `DEPLOY_PHP` when set, otherwise with the CLI next to the PHP the site runs on (some PHP builds on the host have a broken PDO driver, so `DEPLOY_PHP` must only name one the site works with); `deploy --status` shows the binary in `php`. It never touches untracked/ignored files (.env, storage/, vendor/, Filament's published assets). A tracked file that differs from master on the server (IDE upload of unmerged work, hand edit) blocks the deploy; one that already holds master's content is fine. `--status` / `--dry-run` change nothing. Log: `storage/app/deploy/deploy.log`, last result `storage/app/deploy/last.json`, MCP run logs `storage/app/deploy/runs/`. No schedule in code.
  - **`public_html/build` is tracked**: nothing is built on the server. After changing CSS, JS, Tailwind config, Blade views or the classes in `app/Filament/`, run `p artisan view:clear` (Tailwind also reads the compiled views) and `npm run build`, and commit `public_html/build` with the change. The deploy's status warns when the commits change build sources but not the build; `BuildManifestTest` checks the committed manifest and that the build has the app theme's own styles.
  - **Filament's published assets** (`public_html/css|js/filament`, `public_html/css|js/awcodes`) are not tracked: `composer install` regenerates them (`filament:upgrade`), so a tracked copy would differ after every install and block deploys. Every deploy also runs `filament:assets`, which puts them back if they went missing. Locally, run `p artisan filament:assets` after pulling, and keep the IDE's automatic upload off: it would sync the deletion to production, and any upload not on master blocks the next deploy.
  - `public_html/.htaccess` is tracked; if cPanel rewrites it, the deploy refuses until master has the server's copy: commit that copy, never restore the file from git.
  - `~` (the home dir) is the git checkout; `~/api` inside it is the API's own checkout and stays untracked here.
- **Deployment method (old)**: IDE auto-syncs on file save (SFTP). Files created/modified by Claude do NOT auto-sync — manually `scp` them: `scp <file> bigcats:~/<relative-path>`. An upload of something that is not on master blocks the next server-side deploy until it is merged or removed.
- **BEFORE deploying via scp**: always verify the target path exists on the server first (`ssh bigcats "ls <path>"`). NEVER create directories or upload blindly
- **After deploying new CSS/JS**: run `npm run build` locally first, then upload built assets from `public_html/build/`
- **After `scp`, ALWAYS verify** files landed correctly: `ssh bigcats "ls <path>"` or compare with `diff`. Especially for `public_html/build/` assets — compare `manifest.json` between local and production
- **After `.env` or config changes on production**: `ssh bigcats "php artisan config:cache"`

## Database
- **Production**: MariaDB 11, database `bigcatso_new`, user `bigcatso_user`
- **Local**: MariaDB 10.11, database `bigcats`, user `bigcats`@`127.0.0.1` AND `bigcats`@`localhost`
- **Generated columns**: `news.year/month/day` (storedAs SUBSTR of date), `tags.short_name` (storedAs REGEXP_REPLACE of name)
- **Copy prod→local**: `p artisan migrate:fresh --force` then `ssh bigcats "mariadb-dump -u bigcatso_user -p'...' bigcatso_new --no-create-info --skip-triggers --skip-add-locks --ignore-table=bigcatso_new.migrations" | mysql bigcats`

## Architecture
- **Public pages use Filament Panels** (`app/Filament/App/`) — not traditional Laravel controllers/Blade for articles and news
- **ALWAYS use Filament components** — the entire site must have a consistent Filament look and feel. NEVER create custom Blade templates or hand-rolled HTML for content display. Use Filament Infolist, Section, Split, TextEntry, ImageEntry, ViewEntry etc. Custom elements waste iterations trying to match Filament's styling and never look right. Use Filament components from the start.
- **BEFORE implementing any Filament feature**: check Filament source code in `vendor/filament/` and documentation via Context7 to find the RIGHT component. Do NOT guess or assume — Filament has components for most use cases. Read the source to understand what's available (RepeatableEntry, grid layouts, etc.)
- **Rendering collections/related records in Infolist**: Use `RepeatableEntry::make('relationName')` with `->grid(2)` for multi-column layout. RepeatableEntry iterates over relationships and renders each item using Infolist components (ImageEntry, TextEntry, etc.). NEVER create separate TableWidgets or custom Blade loops for content that belongs inside the article — widgets are for supplementary sidebar/footer content (like LatestNews), not for article children or related items that are part of the page content.
- **"Like in widgets" means the approach, not literal widgets** — when user references how widgets render items (Stack, ImageColumn, TextColumn), they mean use the same Filament component approach inside the infolist, NOT create a separate widget. Infolist has equivalent components: ImageEntry, TextEntry, RepeatableEntry with grid().
- **Content display uses Filament Infolist** — articles and news both use `infolist()` on their resource classes. Follow the existing `NewsResource::infolist()` pattern for any new content types.
- **Articles are hierarchical** — self-referential `parent_id`, max depth 6, frontpage is the root (parent_id=null). `XArticleResource` handles public routing with slug chains
- **ViewEntry** for embedding Blade components in Infolist — use `->view()` (mandatory, omitting it throws Exception) and access record via `$getRecord()` in the partial
- **Navigation** is manually built in `AppPanelProvider` from featured article children, not auto-generated from resources

## Gotchas
- **Production PHP uses alt-php84 with nd_pdo_mysql/nd_mysqli** (mysqlnd variants) — the non-nd variants (libmysqlclient) and ea-php84 have a broken PDO driver that returns binary garbage. Do not switch MySQL driver extensions in cPanel's Select PHP Version
- **No cross-database access** — `bigcatso_user` cannot query the API database and vice versa. Cross-DB imports require piping between separate `mysql` connections
- **PHP + Node stack** — Node needed for Vite asset builds (`npm run build`)
- **`.env` is for local dev only** — production uses `.env.production` deployed as `.env`
- **Same MySQL server, separate databases** — but schema migrations still require caution on a live server
- **Both prod and local run MariaDB** — direct `mariadb-dump` import works without workarounds
- **Document root**: `public_html/` (not Laravel default `public/`)
- **`artisan serve` spawns a child PHP process** using `PhpExecutableFinder` which finds system `php` (7.2). The systemd service sets `Environment=PHP_BINARY=/usr/local/bin/p` to force 8.4
- **Log timestamps are UTC**, server clock is CET (UTC+1)
- **One `<title>` per page**: pages print their title through the SEO package (`seo()` at `PanelsRenderHook::HEAD_START`), and the forked Filament base layout (`resources/views/vendor/filament-panels/components/layout/base.blade.php`) prints Filament's `<title>` only when that hook output has none. After a Filament update `FilamentLayoutOverrideTest` fails if the vendor layout changed: copy it again and reapply the two marked changes.
- **`filament()->getHomeUrl()`** resolves to the first navigation item's URL when `homeUrl` is not set on the panel — NOT `/`. The panel has `->homeUrl('/')` to fix this. Do not remove it.
- **`Storage::url()` vs `Storage::disk('public')->url()`** — Default disk (`local`) returns relative paths `/storage/...` that always work. Public disk returns absolute URLs using `APP_URL`. Filament's `ImageEntry`/`ImageColumn` uses `disk('public')` internally. If images break in Filament but work in Blade templates using `Storage::url()`, check `APP_URL` in `.env`
- **Page descriptions** (`description`, `og:description`, `twitter:description`): made by `App\Helpers\Description` from the page's own text, 110-160 characters where the text allows, ending on a sentence or a word. News and articles build theirs in `getDynamicSEOData()`; list pages override `getSEODescription()` of `HasCustomSEO`. Null leaves the general phrase from `config/seo.php`; an empty string leaves the page without a description, so return null.
- **404 and 403 on the public site**: `App\Helpers\ErrorPage` (from `bootstrap/app.php`) shows the page at the asked address with that code. The error-pages package only redirects to its `/404`, and answers 200 there; its plugin is left in the admin panel alone, which works that way. So in public pages just `abort(404)`. Livewire adds its scripts by itself only to a 200, so `AnswersWithItsCode` puts them on these pages. A Livewire request is still redirected to `/404`, which answers it 200: Livewire opens the page only then.
- **Path parameters of public pages**: read them with `request()->route('year')`, not `request('year')`: that one takes the query first, and `?year[]=1` is a 500. New public lists extend `PlainListRecords`, which keeps Filament's table parameters out of the address and shows at most 50 records at once (Filament takes any number from the browser).
- **Requests of visitors to components** (`App\Helpers\LivewireLimits`): on public pages, widgets and the search a guest's request may call only the methods listed there, and any guest's request holds only so many components, calls and updates; anything else gets 400. A new `wire:click` or `$wire.method()` on a public page, or a lazy widget (`__lazyLoad`), needs its method added; `LivewireLimitsTest` finds a missing one on the pages it opens. The sign-in form takes only `authenticate` from a guest: a second step there (a code, a password reset) would need its methods in `FILAMENT_METHODS`. The public search goes through `ShortGlobalSearchProvider` (first 10 words).
- **Properties of public pages and widgets** (`app/Filament/App`): the site sets them, so each public one has `#[Locked]`; `WidgetPropertiesTest` checks it.
- **Tags for visitors**: pick and count them with `Tag::published()` (or `Tag::cloud()`, the same in the cloud's order), never with a bare `whereHas('news')`, which also takes unpublished news.
- **Gallery on species articles** (`SpeciesPhotos` widget): the page picks the photos with `Article::getSpeciesPhotoIds()` and passes their ids; as many as fit beside the text, by the photos' own sizes and the constants there (`TEXT_HEIGHT`, `NEWS_HEIGHT`, `PHOTO_WIDTH`), so that the right column does not get longer than the article. If the news widget there grows or the columns' widths change, measure them again. A photo that fails to load is hidden by its `onerror`.
- **Photo copies**: every place that shows a photo asks `App\Helpers\Thumbnail` for a JPEG copy of the width it needs (`LIST` 480, `WIDGET` 640, `CARD` 960, `MAIN` 1200, `LARGE` 1600; the main photo gets them as a `srcset`, link previews and the feed use `Thumbnail::preview()`), and the photos in the text go through `App\Helpers\ContentImages::shrink()`. New places should do the same, never `Storage::url($record->image)`. Copies are made with GD on the first request, for at most about a second per page (the rest wait for the next visits), and kept in `storage/app/public/thumbnails` (safe to delete at any time); `php artisan thumbnails:make` makes the missing ones for all published news and articles. The originals are never changed; a changed original gets new copies. An original that is light enough for the place, or a GIF, is shown itself. When a copy can't be made, the original is shown and the log says why once a day. If the main column's width changes in the theme, update `Thumbnail::MAIN_SIZES`.
- **Gallery photos gone from Flickr**: `php artisan photos:gone` asks Flickr's image host about every published photo and lists the missing ones; it changes no photo. Its state is in `storage/app/photos-gone.json`: a stopped run goes on when started again. Only a 404, a 410 or a redirect to Flickr's placeholder counts as gone (`App\Helpers\FlickrPhoto`); every other answer is "could not be checked", because Flickr answers some clients with 429 even for photos that exist. Seen on Dec 24, 2026: a removed photo gives a 404 with a short text.
- **`APP_URL` must be `http://127.0.0.1:8000`** for local dev — Filament components depend on it for storage URLs
- **Dev server caches `.env` in memory** — after changing `.env`, restart with `systemctl --user restart bigcats`. `artisan tinker` reads fresh values but the running server does not
- **Filament `<x-filament-panels::page>` grid layout** — uses `auto-cols-fr`, so slot content and footer widgets render side by side, not stacked
- **Texts in `extraImgAttributes()`**: in an infolist's `ImageEntry` escape every value yourself with `e()`, because Filament prints them there as they are; in a table's `ImageColumn` don't, because it escapes them. Never `addslashes()`, which does nothing for HTML. `CaptionsTest` checks the pages.
- **Log**: with `LOG_CHANNEL=daily` (or `LOG_STACK=daily`) there is a file a day (`laravel-YYYY-MM-DD.log`), kept for `LOG_DAILY_DAYS` (14). The same error is written at most 10 times an hour (`App\Logging\RepeatedErrors`, from `bootstrap/app.php`; the same means of the same kind, from the same place in the code and, for a query, in the same component and about the same tables and columns), so the log doesn't show how often a frequent one happened, and so is the warning about a rejected `/mcp` token. The counts are in files (`logging.counts_store`), not in the cache, so they work without the database; only kinds that come from the code may be counted there, because the file cache never deletes anything. `App\Logging\ShortMessageFormatter` keeps an entry on one line, cuts long messages and shows of a trace the nearest 12 calls and the site's own code (no arguments): a gap in the numbers is Laravel's or Filament's code.
- **Addresses of news and articles from the API**: `App\Helpers\Slug::fromTitle()`, never empty and short enough for the column. The API refuses a content of more than 65,535 bytes as HTML, what the column holds; the admin form and `site_admin_save` don't check it. The admin form and `site_admin_save` ask for a slug when the title gives none.
- **Test DB is separate** — the tests use the `bigcats_test` database (pinned in `phpunit.xml`; may be empty). Never convert a Page to ViewRecord if the page must handle missing records gracefully — ViewRecord requires a non-null record and its `mountCanAuthorizeAccess()` trait hook runs during mount lifecycle
