<?php

namespace App\Helpers;

use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;

/** Asks Flickr's image host whether a photo is still there. */
class FlickrPhoto
{
    public const THERE = 'there';
    public const GONE = 'gone';
    /** Too many requests: nothing is known about the photo, and the next ones will get the same answer. */
    public const LIMITED = 'limited';
    /** Any other answer or none. It says nothing about the photo either. */
    public const UNKNOWN = 'unknown';

    /** Not an address to ask Flickr about. */
    public const FOREIGN = 'foreign';

    /** Photo records come from outside: only plain addresses on the image host are asked for. */
    private const ADDRESS = '~^https://(?:live|farm\d+)\.staticflickr\.com/[\w/-]+\.(?:jpg|png|gif)$~D';

    /**
     * Gone only when Flickr says so twice, to a HEAD and to a GET request.
     *
     * @return array{string, string} the verdict and what it rests on
     */
    public static function check(string $url): array
    {
        if (!preg_match(self::ADDRESS, $url)) {
            return [self::FOREIGN, 'not a Flickr image address'];
        }

        $answer = self::ask('HEAD', $url);

        return $answer[0] === self::GONE ? self::ask('GET', $url) : $answer;
    }

    private static function ask(string $method, string $url): array
    {
        try {
            $response = Http::connectTimeout(10)->timeout(20)->withoutRedirecting()->send($method, $url);
        } catch (HttpClientException | TransferException) {
            return [self::UNKNOWN, 'no answer'];
        }

        $status = $response->status();
        $type = preg_match('~^[\w.+-]+/[\w.+-]+~', $response->header('Content-Type'), $m) ? $m[0] : 'no clear type';

        return match (true) {
            $status === 429 => [self::LIMITED, $response->header('Retry-After')],
            $status === 404, $status === 410 => [self::GONE, "answer $status"],
            // Flickr's "This photo is no longer available" picture.
            $response->redirect() && preg_match('~/photo_unavailable\w*\.\w+$~D', $response->header('Location')) === 1
                => [self::GONE, 'sent to the placeholder'],
            $status === 200 && str_starts_with($type, 'image/') => [self::THERE, ''],
            $status === 200 => [self::UNKNOWN, "answer 200, $type"],
            default => [self::UNKNOWN, "answer $status"],
        };
    }
}
