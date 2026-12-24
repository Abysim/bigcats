<?php

namespace App\Helpers;

use Illuminate\Support\Str;

/** A page's description for search engines and link previews, made from the page's own text. */
class Description
{
    /** What the Ahrefs audit advises: a shorter one says little, a longer one is cut in search results. */
    public const MIN = 110;

    public const MAX = 160;

    /** These words take a full stop without ending the sentence. Shorter ones are never taken for its end. */
    private const ABBREVIATIONS = [
        'акад', 'вул', 'грн', 'див', 'доц', 'д-р', 'зоол', 'ім', 'кв', 'лат', 'млн', 'млрд', 'напр', 'обл', 'просп',
        'проф', 'рис', 'смт', 'тис', 'mrs', 'inc', 'ltd', 'vs',
    ];

    /** A cut text doesn't end on these. */
    private const LINKING_WORDS = 'а|або|але|в|від|для|до|з|за|зі|і|із|й|на|не|ні|о|об|по|при|про|та|у|що|чи|як|яка|яке|який|які';

    /** The beginning of an article's or a news story's text; null if it has none. */
    public static function fromHtml(?string $html): ?string
    {
        $paragraphs = self::paragraphs((string) preg_replace('#<(h[1-6])\b.*?</\1>#isu', "\n", (string) $html));

        return self::fromParts($paragraphs ?: self::paragraphs((string) $html));
    }

    /**
     * The parts one after another, each as a sentence of its own: a list's heading and the titles in it.
     *
     * @param iterable<string|null> $parts
     */
    public static function fromParts(iterable $parts): ?string
    {
        $text = collect($parts)
            ->map(fn (?string $part): string => self::clean((string) $part))
            ->filter()
            // With a quote or a bracket at the end the sentence may be over inside it.
            ->map(fn (string $part): string => preg_match('/[.!?…:;,\p{Pd}][»”“"\')]*$/u', $part) ? $part : "$part.")
            ->implode(' ');

        return $text === '' ? null : self::fit($text);
    }

    /** Names after a colon: the page's species or tags. Null without names. */
    public static function fromNames(string $heading, iterable $names): ?string
    {
        $names = collect($names)->map(fn (string $name): string => self::clean($name))->filter();

        return $names->isEmpty() ? null : self::fit(self::clean($heading) . ': ' . $names->implode(', ') . '.');
    }

    /** @return string[] */
    private static function paragraphs(string $html): array
    {
        // Each block is a part of its own, but a bold letter in the middle of a word isn't.
        $html = preg_replace(
            ['#<(script|style)\b.*?</\1>#isu', '#</?(?:p|div|h[1-6]|ul|ol|li|dl|dt|dd|blockquote|table|tr|td|th|figure|figcaption|iframe|hr)\b[^>]*>#iu', '#<br\b[^>]*>#iu'],
            ["\n", "\u{1E}", ' '],
            $html,
        );
        if ($html === null) {
            return []; // not valid UTF-8
        }

        return array_values(array_filter(array_map(
            fn (string $block): string => self::clean(html_entity_decode(strip_tags($block), ENT_QUOTES | ENT_HTML5)),
            explode("\u{1E}", $html),
        )));
    }

    /** One line without invisible characters or double spaces. The joiner stays inside emoji. */
    private static function clean(string $text): string
    {
        $text = preg_replace(['/[\x{AD}\x{200B}\x{200C}\x{200E}\x{200F}\x{2060}\x{FEFF}]+|\x{200D}(?!\p{So})/u', '/[\s\p{Z}\p{Cc}]+/u'], ['', ' '], $text);

        return trim((string) $text);
    }

    /** The text up to the end of a sentence, if that gives enough of it, or else up to the end of a word. */
    private static function fit(string $text): string
    {
        if (Str::length($text) <= self::MAX) {
            return $text;
        }

        // Up to the limit, and a space and a letter after it, which show that the sentence is over.
        $text = Str::substr($text, 0, self::MAX + 2);
        preg_match_all('/[.!?…]+[»”“"\')]*(?=\s[\p{Lu}\d«„“"(])/u', $text, $ends, PREG_OFFSET_CAPTURE);
        foreach (array_reverse($ends[0]) as [$end, $offset]) {
            $sentences = substr($text, 0, $offset + strlen($end));
            $length = Str::length($sentences);
            if ($length >= self::MIN && $length <= self::MAX && self::isWhole($sentences)) {
                return $sentences;
            }
        }

        // One character is for the ellipsis.
        $start = Str::substr($text, 0, self::MAX);
        $words = preg_replace('/\s\S*$/u', '', $start);
        if ($words === $start) {
            return Str::substr($text, 0, self::MAX - 1) . '…';
        }
        do {
            $before = $words;
            // Not on a preposition, a comma or an opening quote (a closing one has no space before it), and not on a
            // number: "50" of "50 000" would be wrong.
            $words = preg_replace(
                ['/[\s\p{Pd},;:.]+$/u', '/\s[«„“"(]+$/u', '/\s(?:' . self::LINKING_WORDS . ')$/iu', '/\s\d[\d\s.,–-]*%?$/u', '/\s%$/u'],
                '',
                $words,
            );
        } while ($words !== $before);

        return $words . '…';
    }

    /** Whether the text ends where its last sentence does, not on an abbreviation, an initial or inside a quotation or brackets. */
    private static function isWhole(string $text): bool
    {
        if (
            substr_count($text, '«') !== substr_count($text, '»')
            || substr_count($text, '(') !== substr_count($text, ')')
            // “ opens a quotation in English and closes one in Ukrainian („…“), so only the pairs count.
            || substr_count($text, '"') % 2 !== 0
            || preg_match_all('/[„“”]/u', $text) % 2 !== 0
        ) {
            return false;
        }
        if (!preg_match('/([\p{L}\d\'’ʼ-]+)\.$/u', $text, $word)) {
            return true;
        }

        return Str::length($word[1]) > (ctype_digit($word[1]) ? 1 : 2)
            && !in_array(Str::lower($word[1]), self::ABBREVIATIONS, true);
    }
}
