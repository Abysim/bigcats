<?php

namespace Tests\Unit;

use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
use PHPUnit\Framework\TestCase;

/**
 * No file that git tracks, or would add, holds a key, token or password from the env files of this machine. The
 * repository is public: a value copied from .env, .env.production or .env.testing into such a file is leaked with
 * the next push. Where the checkout has no env file with a secret, there is nothing to compare and the test passes.
 */
class TrackedSecretsTest extends TestCase
{
    private const SECRET_NAME = '/key|token|secret|pass|pwd|credential/i';

    /** Variables with a secret-looking name whose value is public by design, such as a key that the browser gets. */
    private const PUBLIC = [];

    private const PLACEHOLDER_KEY = 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';

    /** Shorter values are too common to search for. */
    private const MIN_LENGTH = 8;

    /** Larger files are not read. */
    private const MAX_FILE_SIZE = 10 * 1024 * 1024;

    public function test_no_file_git_tracks_or_would_add_holds_a_local_secret(): void
    {
        $root = dirname(__DIR__, 2);
        $files = $this->trackedAndAddableFiles($root);
        if ($files === null) {
            $this->markTestSkipped('git ls-files does not work in this checkout.');
        }

        $secrets = $this->localSecrets($root, $files);

        $found = [];
        foreach ($files as $file) {
            $path = "$root/$file";
            if (!is_file($path) || filesize($path) > self::MAX_FILE_SIZE) {
                continue;
            }
            $content = file_get_contents($path);
            foreach ($secrets as $value => $origin) {
                if (str_contains($content, (string) $value)) {
                    $found[] = "$file holds the value of $origin";
                }
            }
        }

        $this->assertSame([], $found, 'A file that git tracks or would add holds a real key, token or password of this machine. '
            . 'Take the value out of the file (and replace the secret if it was ever pushed), or make git ignore the file.');
    }

    /**
     * The secrets in the env files that git ignores: value => "NAME from file". The values never go to the output.
     *
     * @param  string[]  $files  the files git tracks or would add
     * @return array<string, string>
     */
    private function localSecrets(string $root, array $files): array
    {
        $secrets = [];
        foreach (glob("$root/.env*") as $envFile) {
            $envName = basename($envFile);
            if (!is_file($envFile) || in_array($envName, $files, true)) {
                continue; // a tracked template is one of the files that are searched
            }
            try {
                $values = Dotenv::parse(file_get_contents($envFile));
            } catch (InvalidFileException) {
                $this->fail("$envName is not a valid env file, so its values cannot be compared."); // the parser's own message quotes the line
            }
            foreach ($values as $name => $value) {
                if ($this->isSecret($name, (string) $value)) {
                    $secrets[(string) $value] ??= "$name from $envName";
                }
            }
        }

        return $secrets;
    }

    private function isSecret(string $name, string $value): bool
    {
        return preg_match(self::SECRET_NAME, $name) === 1
            && !str_starts_with($name, 'VITE_') // Vite puts these into the public build
            && !in_array($name, self::PUBLIC, true)
            && strlen($value) >= self::MIN_LENGTH
            && !ctype_lower($value) && !ctype_digit($value) // a dummy such as "password" or "12345678"
            && $value !== self::PLACEHOLDER_KEY;
    }

    /**
     * The files git tracks, and the untracked ones it does not ignore: what `git add -A` would take.
     *
     * @return string[]|null  null where git cannot tell
     */
    private function trackedAndAddableFiles(string $root): ?array
    {
        $process = @proc_open(
            ['git', '-C', $root, 'ls-files', '-z', '--cached', '--others', '--exclude-standard'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            return null;
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process) === 0 ? array_values(array_filter(explode("\0", $output), 'strlen')) : null;
    }
}
