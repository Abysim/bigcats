<?php

namespace App\Http\Controllers;

use App\Models\Tag;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

abstract class Controller
{
    protected const MYSQL_DUPLICATE_ENTRY = 1062;

    /** The bytes that the content columns hold (TEXT). A Cyrillic letter takes two. */
    private const CONTENT_BYTES = 65535;

    /** The answer to a content that its column can't hold, null to one that fits. Counts the finished HTML. */
    protected function contentTooLongResponse(string $html): ?JsonResponse
    {
        $bytes = strlen($html);

        return $bytes > self::CONTENT_BYTES
            ? $this->errorResponse("The content takes $bytes bytes as HTML, more than " . self::CONTENT_BYTES . '.')
            : null;
    }

    protected function safeMarkdown(string $text): string
    {
        return Str::markdown($text, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ]);
    }

    protected function validationErrorResponse(Validator $validator): JsonResponse
    {
        return $this->errorResponse($validator->messages()->all());
    }

    protected function errorResponse(array|string $errors, int $status = 400): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'errors' => (array) $errors,
        ], $status);
    }

    protected function syncTags(array $tagShortNames, Model $model): void
    {
        $model->tags()->sync(Tag::whereIn('short_name', $tagShortNames)->pluck('id'));
    }
}
