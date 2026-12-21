<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /** The only database the tests may use: they empty the one they run on. */
    public const DATABASE = 'bigcats_test';

    public function createApplication()
    {
        $app = parent::createApplication();

        $config = $app['config'];
        $database = $config->get('database.connections.' . $config->get('database.default') . '.database');
        if ($database !== self::DATABASE) {
            throw new RuntimeException('The tests run only on the ' . self::DATABASE . " database, but the configuration names \"$database\": a cached configuration (artisan config:clear) or an exported DB_DATABASE variable overrides phpunit.xml.");
        }

        return $app;
    }
}
