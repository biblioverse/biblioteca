<?php

namespace App\Metadata\Thema;

use App\Entity\ThemaCode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The Thema codes in memory (a few thousand): labels in the reader's language, parents, children, search.
 *
 * @phpstan-type Code array{code: string, parent: ?string, en: string, fr: string, notes: string}
 */
final class ThemaScheme implements ResetInterface
{
    /** Bonus of a branch in search results, by first character of the code */
    private const array PREFERRED_BRANCHES = ['F' => 8, 'X' => 8, '1' => 6, '5' => 4];

    /** @var array<int|string, Code>|null by code (PHP makes numeric codes integer keys) */
    private ?array $codes = null;

    /** @var array<int|string, array{en: string, fr: string}> labels folded for search (lower case, no accents) */
    private array $folded = [];

    /** @var array<string, list<string>> codes by parent ('' for the top level), in code order */
    private array $children = [];

    private ?\Transliterator $transliterator = null;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function isImported(): bool
    {
        return $this->codes() !== [];
    }

    public function has(string $code): bool
    {
        return isset($this->codes()[$code]);
    }

    /**
     * @return Code|null
     */
    public function get(string $code): ?array
    {
        return $this->codes()[$code] ?? null;
    }

    public function label(string $code, string $locale = 'en'): string
    {
        $entry = $this->get($code);
        if ($entry === null) {
            return $code;
        }

        return str_starts_with($locale, 'fr') ? $entry['fr'] : $entry['en'];
    }

    /**
     * The code and its parents, from the top ("F", "FF", "FFP").
     *
     * @return list<string>
     */
    public function path(string $code): array
    {
        $path = [];
        $current = $code;
        while ($current !== null && $this->has($current) && !in_array($current, $path, true)) {
            array_unshift($path, $current);
            $current = $this->get($current)['parent'] ?? null;
        }

        return $path;
    }

    /**
     * @return list<string> the codes under $code (the top-level codes for null), in code order
     */
    public function children(?string $code): array
    {
        $this->codes();

        return $this->children[$code ?? ''] ?? [];
    }

    /**
     * Codes whose code or label matches every word of the query, best first.
     *
     * @return list<string>
     */
    public function search(string $query, string $locale = 'en', int $limit = 30, bool $qualifiers = true): array
    {
        $words = preg_split('/\s+/u', $this->fold($query), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false || $words === []) {
            return [];
        }
        $results = [];
        foreach ($this->codes() as $entry) {
            // Numeric codes ("1") are integer keys: use the code itself
            $value = $entry['code'];
            if (!$qualifiers && ctype_digit($value[0])) {
                continue;
            }
            $folded = $this->folded[$value];
            $own = str_starts_with($locale, 'fr') ? $folded['fr'] : $folded['en'];
            $label = $folded['en'].' '.$folded['fr'];
            $code = strtolower($value);
            $score = 0;
            foreach ($words as $word) {
                if ($code === $word) {
                    $score += 100;
                } elseif (str_contains($label, $word)) {
                    $score += 10 + (preg_match('/\b'.preg_quote($word, '/').'/u', $label) === 1 ? 5 : 0) + (str_starts_with($own, $word) ? 5 : 0);
                } else {
                    continue 2;
                }
            }
            // Libraries are mostly fiction and comics; a place is more often meant than a language
            $score += self::PREFERRED_BRANCHES[$value[0]] ?? 0;
            // General codes (short) before narrow ones
            $results[$value] = $score - strlen($value);
        }
        arsort($results);

        return array_slice(array_map(strval(...), array_keys($results)), 0, $limit);
    }

    #[\Override]
    public function reset(): void
    {
        $this->codes = null;
        $this->folded = [];
        $this->children = [];
    }

    /**
     * @return array<int|string, Code>
     */
    private function codes(): array
    {
        if ($this->codes === null) {
            $this->codes = [];
            /** @var list<array{code: string, parent: ?string, labelEn: string, labelFr: string, notesEn: string}> $rows */
            $rows = $this->entityManager->createQueryBuilder()
                ->select('t.code', 't.parent', 't.labelEn', 't.labelFr', 't.notesEn')
                ->from(ThemaCode::class, 't')
                ->getQuery()
                ->getArrayResult();
            foreach ($rows as $row) {
                $this->codes[$row['code']] = ['code' => $row['code'], 'parent' => $row['parent'], 'en' => $row['labelEn'], 'fr' => $row['labelFr'], 'notes' => $row['notesEn']];
                $this->folded[$row['code']] = ['en' => $this->fold($row['labelEn']), 'fr' => $this->fold($row['labelFr'])];
                $this->children[$row['parent'] ?? ''][] = $row['code'];
            }
            foreach ($this->children as &$list) {
                sort($list, SORT_STRING);
            }
        }

        return $this->codes;
    }

    private function fold(string $text): string
    {
        // One transliterator for all the labels: creating it is what costs
        $this->transliterator ??= \Transliterator::create('Any-Latin; Latin-ASCII; Lower()');

        return $this->transliterator instanceof \Transliterator ? (string) $this->transliterator->transliterate($text) : mb_strtolower($text);
    }
}
