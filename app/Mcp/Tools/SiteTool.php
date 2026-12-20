<?php

namespace App\Mcp\Tools;

use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

abstract class SiteTool extends Tool
{
    /**
     * Tool arguments as a form or the HTTP endpoints see them: the MCP transport reads the raw body, so TrimStrings
     * and ConvertEmptyStringsToNull don't run. Empty top-level arguments are dropped, as an absent query parameter.
     */
    protected function input(Request $request): array
    {
        $clean = function ($value) use (&$clean) {
            if (is_array($value)) {
                return array_map($clean, $value);
            }
            if (is_string($value)) {
                $value = trim($value);

                return $value === '' ? null : $value;
            }

            return $value;
        };

        return array_filter($clean($request->all()), fn ($v) => $v !== null);
    }

    /** A line in the Laravel log for each write, so the logs show what was done through MCP. */
    protected function note(string $line): void
    {
        Log::info('mcp ' . $this->name() . ': ' . $line);
    }

    /** Response::json() escapes non-ASCII, which triples Ukrainian text. */
    protected function json(mixed $data): Response
    {
        return Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** The PHP CLI for background artisan runs: the one the deploy uses. */
    protected function php(): string
    {
        return \App\Services\Deploy\Deployer::phpBinary();
    }
}
