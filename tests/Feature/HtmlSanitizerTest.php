<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;
use Tests\TestCase;

class HtmlSanitizerTest extends TestCase
{
    public static function allowedVideoSources(): array
    {
        return [
            'youtube' => ['https://www.youtube.com/embed/abc123'],
            'vimeo' => ['https://player.vimeo.com/video/123456'],
            'dailymotion' => ['https://www.dailymotion.com/embed/video/x8abc12'],
        ];
    }

    public static function foreignSources(): array
    {
        return [
            'other host' => ['https://evil.example/embed'],
            'lookalike host' => ['https://www.youtube.com.evil.example/embed'],
            'userinfo' => ['https://www.youtube.com@evil.example/'],
            'backslash before userinfo' => ['https://evil.example\\@www.youtube.com/'],
            'entity-encoded backslash' => ['https://evil.example&#92;@www.youtube.com/'],
            'javascript scheme' => ['javascript://www.youtube.com/%0aalert(1)'],
            'data scheme' => ['data:text/html;base64,PGgxPmhpPC9oMT4='],
        ];
    }

    #[DataProvider('allowedVideoSources')]
    public function test_keeps_iframe_from_allowed_video_host(string $src): void
    {
        $this->assertSame($src, $this->sanitizedIframeSrc($src));
    }

    #[DataProvider('foreignSources')]
    public function test_strips_iframe_src_pointing_elsewhere(string $src): void
    {
        $this->assertNull($this->sanitizedIframeSrc($src));
    }

    /**
     * $src goes into the markup as is, so it may hold character references.
     */
    private function sanitizedIframeSrc(string $src): ?string
    {
        $html = app(HtmlSanitizerInterface::class)->sanitize('<iframe src="' . $src . '"></iframe>');

        $dom = new \DOMDocument();
        $dom->loadHTML($html, LIBXML_NOERROR);
        $iframe = $dom->getElementsByTagName('iframe')->item(0);

        return $iframe?->getAttribute('src') ?: null;
    }
}
