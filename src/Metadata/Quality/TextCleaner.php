<?php

namespace App\Metadata\Quality;

/**
 * Deterministic clean-up of book descriptions: publisher HTML, LLM markdown, chatty preambles and closings.
 */
final class TextCleaner
{
    /**
     * Openings like "Voici un résumé du livre :" or "Sure! Here is a summary:".
     */
    private const string PREAMBLE = '/^\s*(?:(?:sure|certainly|of course|absolutely|bien sûr|certainement|d\'accord|ok(?:ay)?)\s*[!,.]\s*)?(?:voici|voilà|here is|here\'s|below is|ci-dessous)\b[^\n]{0,160}?[:.]\s*\n*/iu';

    /**
     * A leading label: "Résumé :", "**Summary**:", "Synopsis -".
     */
    private const string LABEL = '/^\s*(?:(?:résumé|resume|summary|synopsis|description|quatrième de couverture)\s*[:\-–]|présentation de l\'éditeur\s*[:\-–]?)\s*/iu';

    /**
     * Closing remarks of a chat assistant.
     */
    private const string CLOSING = '/\n+[^\n]*(?:n\'hésitez pas|j\'espère que|si vous (?:souhaitez|voulez|avez besoin)|let me know|i hope this|feel free|would you like|voulez-vous)[^\n]*\s*$/iu';

    public static function clean(string $text): string
    {
        $text = self::htmlToText($text);
        $text = self::markdownToText($text);

        $text = preg_replace(self::PREAMBLE, '', $text, 1) ?? $text;
        $text = preg_replace(self::LABEL, '', $text, 1) ?? $text;
        $text = preg_replace(self::CLOSING, '', $text) ?? $text;

        return self::normalizeWhitespace($text);
    }

    public static function hasHtml(string $text): bool
    {
        return preg_match('/<\/?(?:p|div|span|br|b|i|em|strong|ul|ol|li|h\d|a|font)\b[^>]*>/i', $text) === 1
            || preg_match('/&(?:nbsp|amp|eacute|egrave|rsquo|#\d+);/i', $text) === 1;
    }

    /**
     * A list needs at least two items: a single line starting with "- " is a dialogue, "1949. " is a year.
     */
    private const string LIST_ITEMS = '/(?:^[ \t]*(?:[-*•]|\d{1,2}\.)[ \t]+\S[^\n]*\n?){2,}/mu';

    private const string ITALIC = '/(?<![\w*])\*([^*\s][^*\n]*?)\*(?![\w*])/u';

    public static function hasMarkdown(string $text): bool
    {
        return preg_match('/\*\*[^*\n]+\*\*|__[^_\n]+__|^\s{0,3}#{1,6}\s|```|\[[^\]\n]+\]\([^)\s]+\)/mu', $text) === 1
            || preg_match(self::ITALIC, $text) === 1
            || preg_match(self::LIST_ITEMS, $text) === 1;
    }

    public static function hasPreamble(string $text): bool
    {
        $text = self::markdownToText(self::htmlToText($text));

        return preg_match(self::PREAMBLE, $text) === 1 || preg_match(self::LABEL, $text) === 1 || preg_match(self::CLOSING, $text) === 1;
    }

    private static function htmlToText(string $text): string
    {
        if (!self::hasHtml($text)) {
            return $text;
        }
        // Block elements become line breaks
        $text = preg_replace('/<\s*br\s*\/?>|<\/\s*(?:p|div|li|h\d)\s*>/i', "\n", $text) ?? $text;
        $text = preg_replace('/<\s*li\b[^>]*>/i', "\n", $text) ?? $text;
        $text = strip_tags($text);

        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function markdownToText(string $text): string
    {
        if (!self::hasMarkdown($text)) {
            return $text;
        }
        $text = preg_replace('/```[a-z]*\n?|```/i', '', $text) ?? $text;
        $text = preg_replace('/\[([^\]\n]+)\]\([^)\s]+\)/u', '$1', $text) ?? $text;
        $text = preg_replace('/\*\*([^*\n]+)\*\*|__([^_\n]+)__/u', '$1$2', $text) ?? $text;
        $text = preg_replace(self::ITALIC, '$1', $text) ?? $text;
        // Headings are dropped: a summary has no sections
        $text = preg_replace('/^\s{0,3}#{1,6}\s+[^\n]*\n?/mu', '', $text) ?? $text;
        // Bullet points become sentences
        $text = preg_replace_callback(self::LIST_ITEMS, static fn (array $m) => preg_replace('/^[ \t]*(?:[-*•]|\d{1,2}\.)[ \t]+/mu', '', $m[0]) ?? $m[0], $text) ?? $text;

        return $text;
    }

    private static function normalizeWhitespace(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $text);
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/ *\n */u', "\n", $text) ?? $text;
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;

        return trim($text);
    }
}
