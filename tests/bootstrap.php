<?php

// The tests read their settings from .env.testing, which is not tracked. A checkout that has none gets it from
// the tracked template, so the tests never fall back to the working .env.
$root = dirname(__DIR__);

if (!file_exists("$root/.env.testing")) {
    copy("$root/.env.testing.example", "$root/.env.testing");
}

require "$root/vendor/autoload.php";
