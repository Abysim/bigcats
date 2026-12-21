<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The tracked test settings hold placeholders only. A real key, token or password must never be committed: the
 * repository is public, and so is everything in its history.
 */
class TestSettingsTest extends TestCase
{
    private const PLACEHOLDER_KEY = 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';

    private const SECRET_NAME = '/key|token|secret|pass|pwd|credential/i';

    public function test_phpunit_pins_the_placeholder_key_and_the_test_database(): void
    {
        $env = [];
        foreach (simplexml_load_file($this->path('phpunit.xml'))->php->env as $node) {
            $env[(string) $node['name']] = ['value' => (string) $node['value'], 'force' => (string) $node['force']];
        }

        $this->assertSame(['value' => self::PLACEHOLDER_KEY, 'force' => 'true'], $env['APP_KEY'] ?? null);
        $this->assertSame(['value' => 'mysql', 'force' => 'true'], $env['DB_CONNECTION'] ?? null);
        $this->assertSame(['value' => \Tests\TestCase::DATABASE, 'force' => 'true'], $env['DB_DATABASE'] ?? null);
        $this->assertHoldsNoSecret(array_map(fn (array $entry) => $entry['value'], $env), 'phpunit.xml');
    }

    public function test_the_env_template_holds_placeholders_only(): void
    {
        $env = [];
        foreach (file($this->path('.env.testing.example'), FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^([A-Za-z0-9_]+)=(.*)$/', $line, $m)) {
                $env[$m[1]] = trim($m[2], " \t\"'");
            }
        }

        $this->assertSame(self::PLACEHOLDER_KEY, $env['APP_KEY'] ?? null);
        $this->assertSame(\Tests\TestCase::DATABASE, $env['DB_DATABASE'] ?? null);
        $this->assertHoldsNoSecret($env, '.env.testing.example');
    }

    public function test_git_ignores_every_env_file_but_the_templates(): void
    {
        $rules = file($this->path('.gitignore'), FILE_IGNORE_NEW_LINES);

        foreach (['.env', '.env.*', '!.env.example', '!.env.testing.example'] as $rule) {
            $this->assertContains($rule, $rules, ".gitignore must keep every env file except the two templates out of git: the rule $rule is missing.");
        }
    }

    private function assertHoldsNoSecret(array $env, string $file): void
    {
        foreach ($env as $name => $value) {
            if (preg_match(self::SECRET_NAME, $name)) {
                $this->assertContains($value, ['', self::PLACEHOLDER_KEY], "$file: $name must be empty or the all-zero placeholder, never a real value.");
            }
        }
    }

    private function path(string $file): string
    {
        return dirname(__DIR__, 2) . '/' . $file;
    }
}
