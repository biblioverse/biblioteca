<?php

namespace App\Metadata\Quality;

/**
 * Small stop-word based language detector, good enough to tell which language a summary is written in.
 */
final class LanguageDetector
{
    private const array STOPWORDS = [
        'fr' => ['le', 'la', 'les', 'des', 'du', 'un', 'une', 'et', 'est', 'dans', 'qui', 'que', 'pour', 'sur', 'avec', 'pas', 'il', 'elle', 'ce', 'son', 'sa', 'ses', 'au', 'aux', 'mais', 'leur', 'où'],
        'en' => ['the', 'and', 'of', 'to', 'is', 'in', 'that', 'his', 'her', 'with', 'for', 'as', 'on', 'he', 'she', 'it', 'by', 'from', 'this', 'their', 'who', 'was', 'an', 'but', 'they'],
        'de' => ['der', 'die', 'das', 'und', 'ist', 'nicht', 'mit', 'sich', 'des', 'den', 'ein', 'eine', 'zu', 'auf', 'für', 'von', 'dem', 'im', 'sie', 'er', 'auch', 'wird'],
        'es' => ['el', 'los', 'las', 'del', 'y', 'es', 'en', 'que', 'por', 'con', 'una', 'para', 'su', 'sus', 'al', 'como', 'pero', 'se', 'lo', 'más'],
        'it' => ['il', 'lo', 'gli', 'della', 'di', 'che', 'è', 'per', 'con', 'una', 'del', 'non', 'sono', 'nel', 'alla', 'come', 'ma', 'si', 'anche', 'suo'],
        'nl' => ['de', 'het', 'een', 'en', 'van', 'is', 'dat', 'op', 'te', 'zijn', 'met', 'voor', 'niet', 'aan', 'hij', 'zij', 'door', 'maar', 'ook', 'om'],
        'pt' => ['o', 'os', 'as', 'do', 'da', 'dos', 'das', 'e', 'é', 'em', 'que', 'por', 'com', 'uma', 'para', 'seu', 'sua', 'não', 'mais', 'como'],
    ];

    /**
     * @return ?string ISO 639-1 code, or null when the text is too short or ambiguous
     */
    public static function detect(string $text): ?string
    {
        $words = preg_split('/[^\p{L}\']+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
        $words = is_array($words) ? $words : [];
        if (count($words) < 8) {
            return null;
        }
        $counts = array_count_values($words);

        $scores = [];
        foreach (self::STOPWORDS as $language => $stopwords) {
            $scores[$language] = array_sum(array_intersect_key($counts, array_flip($stopwords)));
        }
        arsort($scores);
        [$best, $second] = array_pad(array_values($scores), 2, 0);
        if ($best < 3 || $best < $second * 1.5) {
            return null;
        }

        return array_key_first($scores);
    }

    /**
     * "fr", "fr_FR", "fre", "French" or "français" to "fr".
     */
    public static function normalize(?string $language): ?string
    {
        if ($language === null || trim($language) === '') {
            return null;
        }
        $language = strtolower(trim($language));
        $aliases = ['fre' => 'fr', 'fra' => 'fr', 'french' => 'fr', 'français' => 'fr', 'francais' => 'fr', 'eng' => 'en', 'english' => 'en', 'anglais' => 'en', 'ger' => 'de', 'deu' => 'de', 'german' => 'de', 'spa' => 'es', 'spanish' => 'es', 'ita' => 'it', 'italian' => 'it', 'dut' => 'nl', 'nld' => 'nl', 'por' => 'pt'];

        return $aliases[$language] ?? (preg_match('/^([a-z]{2})(?:[-_][a-z]{2,4})?$/', $language, $m) === 1 ? $m[1] : null);
    }
}
