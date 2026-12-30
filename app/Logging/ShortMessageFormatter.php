<?php

namespace App\Logging;

use Monolog\Formatter\LineFormatter;
use Monolog\LogRecord;
use Throwable;

/**
 * Laravel's log lines, but short, and with one line for each entry, whatever the texts in it hold: a message may repeat
 * what the request sent. Only the lines of an error's trace follow it, each with its number.
 */
class ShortMessageFormatter extends LineFormatter
{
    private const MESSAGE = 2000;

    /** The nearest calls of a trace. Of those before them, only the site's own code and templates. */
    private const CALLS = 12;

    private const SITE_CALLS = 20;

    public function __construct()
    {
        // As in Laravel's LogManager::formatter(), but without line breaks and traces in the line itself.
        parent::__construct(null, 'Y-m-d H:i:s', false, true, false);
    }

    public function format(LogRecord $record): string
    {
        $line = parent::format($record->with(message: self::text($record->message)));
        $error = $record->context['exception'] ?? null;

        return $error instanceof Throwable ? $line . self::trace($error) : $line;
    }

    protected function normalizeException(Throwable $e, int $depth = 0): string
    {
        $line = self::headline($e, self::MESSAGE);
        // The outer errors mostly repeat the text of the one that they wrap.
        while (($e = $e->getPrevious()) !== null) {
            $line .= ' [previous exception] ' . self::headline($e, $e->getPrevious() === null ? self::MESSAGE : 200);
        }

        return $line;
    }

    private static function headline(Throwable $e, int $length): string
    {
        return '[object] (' . $e::class . '(code: ' . $e->getCode() . '): ' . self::text($e->getMessage(), $length)
            . ' at ' . $e->getFile() . ':' . $e->getLine() . ')';
    }

    /** Of the first error alone: those that wrap it came through the same calls. Without the arguments. */
    private static function trace(Throwable $e): string
    {
        while ($e->getPrevious() !== null) {
            $e = $e->getPrevious();
        }

        $lines = "[stacktrace]\n";
        $siteCalls = 0;
        foreach ($e->getTrace() as $i => $call) {
            $file = $call['file'] ?? '[internal function]';
            if ($i < self::CALLS || (RepeatedErrors::isSiteCode($file) && ++$siteCalls <= self::SITE_CALLS)) {
                $lines .= self::text("#$i $file(" . ($call['line'] ?? '') . '): ' . ($call['class'] ?? '') . ($call['type'] ?? '')
                    . $call['function'] . '()', 500) . "\n";
            }
        }

        return $lines;
    }

    /** In one line, without control characters, and not too long. */
    private static function text(string $text, int $length = self::MESSAGE): string
    {
        $isLong = strlen($text) > $length;

        return preg_replace('/[\x00-\x1F\x7F]+/', ' ', $isLong ? mb_strcut($text, 0, $length) : $text) . ($isLong ? '…' : '');
    }
}
