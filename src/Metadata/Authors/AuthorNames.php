<?php

namespace App\Metadata\Authors;

/**
 * Compares author names the way people read them: without case, accents, punctuation or the order of the parts.
 */
final class AuthorNames
{
    private const array PLACEHOLDERS = ['unknown', 'inconnu', 'anonymous', 'anonyme', 'anon', 'collectif', 'collective', 'various', 'divers', 'various authors', 'auteurs divers', 'n a', 'na', 'none', 'aucun', 'author', 'auteur'];

    /**
     * "Tolkien, J. R. R.", "J.R.R. Tolkien" and "jrr TOLKIEN" all give "jrr tolkien".
     */
    public static function key(string $name): string
    {
        $name = trim($name);
        // "Last, First" (one comma, the last name first)
        if (substr_count($name, ',') === 1) {
            [$last, $first] = array_map(trim(...), explode(',', $name));
            $name = $first.' '.$last;
        }
        $ascii = (string) transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $name);
        // Initials are glued together: "j. r. r." and "j.r.r." are the same
        $ascii = (string) preg_replace('/\b([a-z])\.\s*(?=[a-z]\b\.?)/', '$1', $ascii);
        $tokens = preg_split('/[^a-z0-9]+/', $ascii, -1, PREG_SPLIT_NO_EMPTY);
        $tokens = $tokens === false ? [] : $tokens;
        sort($tokens);

        return implode(' ', $tokens);
    }

    /**
     * How close two keys are, from 0 to 1 (1: the same).
     */
    public static function similarity(string $a, string $b): float
    {
        if ($a === $b) {
            return 1.0;
        }
        $length = max(strlen($a), strlen($b));
        if ($length === 0 || $length > 255) {
            return 0.0;
        }

        return 1 - levenshtein($a, $b) / $length;
    }

    /**
     * Why a name probably is not (only) an author's name, null when it looks fine.
     *
     * @return 'placeholder'|'filename'|'several'|'role'|null
     */
    public static function problem(string $name): ?string
    {
        $lower = mb_strtolower(trim($name));
        $plain = trim((string) preg_replace('/[^a-z]+/', ' ', (string) transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $lower)));

        return match (true) {
            $plain === '' || in_array($plain, self::PLACEHOLDERS, true) => 'placeholder',
            // "Melville - Moby Dick - 01", "author.epub", volume numbers
            str_contains($lower, ' - ') || preg_match('/\.(epub|pdf|cb[rz7t]|mobi)$/', $lower) === 1 || preg_match('/\b\d{2,}\b/', $lower) === 1 => 'filename',
            preg_match('/\(?\b(trad(uction|ucteur|uit)?|translat(or|ed|ion)|illustr\w*|ed(itor|ited)?\.?|éd(iteur|ition)?|préface|preface|foreword|introduction)\b\)?/u', $lower) === 1 => 'role',
            preg_match('/\s(&|and|et|und|y)\s|;|\//u', $lower) === 1 || substr_count($lower, ',') > 1 => 'several',
            default => null,
        };
    }
}
