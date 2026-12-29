<?php

namespace App\Logging;

use Monolog\Formatter\LineFormatter;
use Monolog\LogRecord;
use Throwable;

/** Laravel's log lines with long messages cut: a message may repeat what the request sent. The traces stay whole. */
class ShortMessageFormatter extends LineFormatter
{
    private const MESSAGE = 2000;

    public function __construct()
    {
        // As in Laravel's LogManager::formatter().
        parent::__construct(null, 'Y-m-d H:i:s', true, true, true);
    }

    public function format(LogRecord $record): string
    {
        return parent::format($record->with(message: self::cut($record->message)));
    }

    protected function normalizeException(Throwable $e, int $depth = 0): string
    {
        $text = parent::normalizeException($e, $depth);
        for (; $e !== null; $e = $e->getPrevious()) {
            $text = str_replace($e->getMessage(), self::cut($e->getMessage()), $text);
        }

        return $text;
    }

    private static function cut(string $message): string
    {
        return strlen($message) > self::MESSAGE ? mb_strcut($message, 0, self::MESSAGE) . '…' : $message;
    }
}
