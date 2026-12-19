<?php

// Server-side deploy (`php artisan deploy`, MCP tool `deploy`): the server pulls the branch from the public GitHub
// repository itself, because the host firewall bans outside clients that call it often (a push from GitHub Actions
// would be one of them).
return [
    // Public HTTPS URL: no key or token is needed to fetch it.
    'repo' => env('DEPLOY_REPO', 'https://github.com/Abysim/bigcats.git'),

    'branch' => env('DEPLOY_BRANCH', 'master'),

    'git' => env('DEPLOY_GIT', 'git'),

    // PHP CLI for composer and artisan. Empty means the one next to the running PHP. On bigcats the default `php` in
    // PATH (/opt/alt/php83) has a broken PDO driver, so set this to /opt/cpanel/ea-php83/root/usr/bin/php there if
    // the web server's PHP is not that one.
    'php' => env('DEPLOY_PHP'),

    // composer.phar to run `install --no-dev` with when composer.json or composer.lock changed (composer is not in
    // PATH on bigcats).
    'composer' => env('DEPLOY_COMPOSER', '/opt/cpanel/ea-wappspector/composer.phar'),
];
