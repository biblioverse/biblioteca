<?php

declare(strict_types=1);

namespace App\Metadata\Quality;

/**
 * Finds what is wrong with a summary.
 */
final class SummaryInspector
{
    /**
     * "I couldn't find this book", "Il semble que…", "Malheureusement…": the model didn't know and said so (or invented).
     */
    private const string REFUSAL = '/(?:'
        // English
        .'\\bi(?:\'m| am) (?:sorry|unable|not (?:sure|aware|able))|\\bi (?:could|can)(?:not|n\'t) (?:find|locate|provide)|\\bi (?:do not|don\'t) have (?:any |specific |enough )?(?:information|details|access)'
        .'|\\bthere (?:is|seems to be|appears to be) no (?:book|information|record)|\\bis not a book (?:by|from)|\\bas an ai\\b|\\bmy knowledge cutoff'
        // French
        .'|\\bje n\'ai (?:pas (?:trouvé|d\'informations?|accès|connaissance)|aucune information)|\\bje ne (?:dispose|connais|trouve|peux pas)\\b'
        .'|\\baucune information (?:sur|concernant|disponible|précise)|\\bpas d\'informations? (?:sur|concernant|disponibles?|précises?)'
        .'|\\bil semble qu\'il n\'(?:y ait|existe)|\\bil semble que (?:ce|le) (?:livre|titre|tome)|\\b(?:ce|le) (?:livre|titre) (?:n\'existe pas|ne semble pas exister)'
        .'|\\ben tant qu\'(?:ia|intelligence artificielle)\\b|\\bmalheureusement,? je\\b|\\bdésolée?,? (?:je|mais)\\b'
        .')/iu';

    /**
     * @param ?string $expectedLanguage ISO 639-1 code; the language isn't checked when null
     *
     * @return list<SummaryIssue>
     */
    public static function inspect(?string $summary, ?string $expectedLanguage = null): array
    {
        $summary = trim((string) $summary);
        if ($summary === '') {
            return [SummaryIssue::Empty];
        }

        $issues = [];
        if (TextCleaner::hasHtml($summary)) {
            $issues[] = SummaryIssue::Html;
        }
        if (TextCleaner::hasMarkdown($summary)) {
            $issues[] = SummaryIssue::Markdown;
        }
        if (TextCleaner::hasPreamble($summary)) {
            $issues[] = SummaryIssue::Preamble;
        }

        $text = TextCleaner::clean($summary);
        if (preg_match(self::REFUSAL, $text) === 1) {
            $issues[] = SummaryIssue::Refusal;
        }

        $expectedLanguage = LanguageDetector::normalize($expectedLanguage);
        $detected = LanguageDetector::detect($text);
        if ($expectedLanguage !== null && $detected !== null && $detected !== $expectedLanguage) {
            $issues[] = SummaryIssue::WrongLanguage;
        }

        return $issues;
    }
}
