# Project: BigCats (Laravel 11 — Public Website)

## CRITICAL: Production Safety
- **This is a live public website visited by many users. There is no staging environment.**
- **NEVER deploy changes without explicit user approval.** Do not run artisan commands on production, push code, or trigger deployments unless the user directly asks.
- **NEVER modify the database** (migrations, tinker queries, raw SQL) without explicit user approval — the DB is shared with the API project and serves live traffic.
- **NEVER use destructive git commands** (`git checkout <file>`, `git restore`, `git reset --hard`, `git stash`) — these destroy uncommitted changes. Use surgical edits to revert specific changes.

## Overview
Public-facing Laravel 11 website for big cats content. Hosted on the same server as the `../api` project (separate databases, shared hosting).

## Tech Stack
- **Framework**: Laravel 11
- **Language**: PHP 8.3
- **`p`** = `/usr/local/bin/p` (PHP 8.3 binary, NOT an alias). **ALWAYS use `p` locally, NEVER `php`** — system `php` is 7.2 and will break Laravel. Other projects depend on system PHP staying at 7.2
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
- **PHP**: `ssh bigcats "/opt/cpanel/ea-php83/root/usr/bin/php artisan <command>"` — do NOT use default `php` (it's `/opt/alt/php83` which has a broken PDO driver that returns integers as binary strings)
- **Composer**: `ssh bigcats "/opt/cpanel/ea-php83/root/usr/bin/php /opt/cpanel/ea-wappspector/composer.phar <command>"`
- **Server path**: `~` (home directory `/home/bigcatso/`) — do NOT use `~/bigcats`, it does not exist

## MCP server
- `/mcp` (`routes/ai.php`, `App\Mcp\Servers\SiteServer`, tools in `App\Mcp\Tools`) — laravel/mcp behind `throttle:120,1` and `api.token:mcp` (bearer `MCP_API_TOKEN`). Claude can't connect here directly (the host firewall drops claude.ai's OAuth requests): the connector is the same as the API's, `https://bot.abysim.com/mcp`: the gateway in the telegram-bot repo (`mcp-gateway/`, `servers.php`) does the OAuth, lists the API's and the site's tools together and forwards the site's calls here with the token. The site's own tools are named `site_*` so the gateway routes them by name; `deploy`, `logs` and `artisan` share their names with the API's, and the gateway lists each once with a required `project` argument (`api` or `site`) that it routes by and strips, so keep their arguments compatible with the API's. The gateway's upstream must be exactly `APP_URL` + `/mcp` over https: `HttpRedirectMiddleware` answers any other host with a 301.
- Tools: `site_admin_list`, `site_admin_get`, `site_admin_save`, `site_admin_delete` (the Filament admin resources' lists, Edit pages, Create/Edit save, table toggles and Delete, through `App\Mcp\AdminRecords`, which holds the forms' fields and rules: change it with the resources), `logs`, `artisan` (sitemap:generate and cache commands, in the background, output in `storage/app/mcp-artisan/`; `--env` is refused). `site_admin_save` cleans news and article content with `Str::sanitizeHtml()` (the `HtmlSanitizerInterface` binding) and takes only http(s) for `source_url`; the news source link renders through `App\Helpers\SourceLink`, which escapes it., `deploy`. Writes log a `mcp <tool>:` line in the Laravel log. Log lines and command output go through `App\Mcp\Secrets::scrub()` and come back in `untrusted_*` fields.
- Revoke access: change `MCP_API_TOKEN` here and in the gateway's `~/web/bot.abysim.com/private/mcp_config.php`, then `config:cache`.

## Testing
- **Run tests locally**: `p vendor/bin/phpunit --no-coverage`

## Environment Files
- **`.env`** — local development config (XAMPP). **NEVER deploy this to production.**
- **`.env.production`** — production config. When deploying, this file is deployed as `.env` on the server.
- **`.env.example`** — template only

## Deployment
- **Server-side deploy from GitHub** (`php artisan deploy`, MCP tool `deploy`, `App\Services\Deploy\Deployer`, config `config/deploy.php`, a port of the API project's): the server fetches `master` from the public repo itself (the host firewall bans clients that call it often, so no GitHub Action pushes), fast-forwards the checkout in `~`, runs `composer install --no-dev` only when composer.json/lock changed, `migrate --force` only with `--migrate`, then `filament:assets` and `config:cache`. It runs them with `DEPLOY_PHP` when set, otherwise with the CLI next to the PHP the site runs on (some PHP builds on the host have a broken PDO driver, so `DEPLOY_PHP` must only name one the site works with); `deploy --status` shows the binary in `php`. It never touches untracked/ignored files (.env, storage/, vendor/, Filament's published assets). A tracked file that differs from master on the server (IDE upload of unmerged work, hand edit) blocks the deploy; one that already holds master's content is fine. `--status` / `--dry-run` change nothing. Log: `storage/app/deploy/deploy.log`, last result `storage/app/deploy/last.json`, MCP run logs `storage/app/deploy/runs/`. No schedule in code.
  - **`public_html/build` is tracked**: nothing is built on the server. After changing CSS, JS, Tailwind config or Blade views, run `npm run build` and commit `public_html/build` with the change. The deploy's status warns when the commits change build sources but not the build; `BuildManifestTest` checks the committed manifest.
  - **Filament's published assets** (`public_html/css|js/filament`, `public_html/css|js/awcodes`) are not tracked: `composer install` regenerates them (`filament:upgrade`), so a tracked copy would differ after every install and block deploys. Every deploy also runs `filament:assets`, which puts them back if they went missing. Locally, run `p artisan filament:assets` after pulling, and keep the IDE's automatic upload off: it would sync the deletion to production, and any upload not on master blocks the next deploy.
  - `public_html/.htaccess` is tracked; if cPanel rewrites it, the deploy refuses until master has the server's copy: commit that copy, never restore the file from git.
  - `~` (the home dir) is the git checkout; `~/api` inside it is the API's own checkout and stays untracked here.
- **Deployment method (old)**: IDE auto-syncs on file save (SFTP). Files created/modified by Claude do NOT auto-sync — manually `scp` them: `scp <file> bigcats:~/<relative-path>`. An upload of something that is not on master blocks the next server-side deploy until it is merged or removed.
- **BEFORE deploying via scp**: always verify the target path exists on the server first (`ssh bigcats "ls <path>"`). NEVER create directories or upload blindly
- **After deploying new CSS/JS**: run `npm run build` locally first, then upload built assets from `public_html/build/`
- **After `scp`, ALWAYS verify** files landed correctly: `ssh bigcats "ls <path>"` or compare with `diff`. Especially for `public_html/build/` assets — compare `manifest.json` between local and production
- **After `.env` or config changes on production**: `ssh bigcats "/opt/cpanel/ea-php83/root/usr/bin/php artisan config:cache"`

## Database
- **Production**: MariaDB 11, database `bigcatso_new`, user `bigcatso_user`
- **Local**: MariaDB 10.11, database `bigcats`, user `bigcats`@`127.0.0.1` AND `bigcats`@`localhost`
- **Generated columns**: `news.year/month/day` (storedAs SUBSTR of date), `tags.short_name` (storedAs REGEXP_REPLACE of name)
- **Copy prod→local**: `p artisan migrate:fresh --force` then `ssh bigcats "mariadb-dump -u bigcatso_user -p'...' bigcatso_new --no-create-info --skip-triggers --skip-add-locks --ignore-table=bigcatso_new.migrations" | mysql bigcats`

## Gotchas
- **No cross-database access** — `bigcatso_user` cannot query the API database and vice versa. Cross-DB imports require piping between separate `mysql` connections
- **PHP + Node stack** — Node needed for Vite asset builds (`npm run build`)
- **`.env` is for local dev only** — production uses `.env.production` deployed as `.env`
- **Same MySQL server, separate databases** — but schema migrations still require caution on a live server
- **Both prod and local run MariaDB** — direct `mariadb-dump` import works without workarounds
- **Document root**: `public_html/` (not Laravel default `public/`)
- **`artisan serve` spawns a child PHP process** using `PhpExecutableFinder` which finds system `php` (7.2). The systemd service sets `Environment=PHP_BINARY=/usr/local/bin/p` to force 8.3
- **Log timestamps are UTC**, server clock is CET (UTC+1)
