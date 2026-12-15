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
    /** @var array<int|string, Code>|null by code (PHP makes numeric codes integer keys) */
    private ?array $codes = null;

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
        $children = [];
        foreach ($this->codes() as $entry) {
            if ($entry['parent'] === $code) {
                $children[] = $entry['code'];
            }
        }
        sort($children, SORT_STRING);

        return $children;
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
            $label = $this->fold($this->label($value, $locale).' '.(str_starts_with($locale, 'fr') ? $entry['en'] : $entry['fr']));
            $code = strtolower($value);
            $score = 0;
            foreach ($words as $word) {
                if ($code === $word) {
                    $score += 100;
                } elseif (str_contains($label, $word)) {
                    $score += 10 + (preg_match('/\b'.preg_quote($word, '/').'/u', $label) === 1 ? 5 : 0);
                } else {
                    continue 2;
                }
            }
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
            }
        }

        return $this->codes;
    }

    private function fold(string $text): string
    {
        return (string) transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $text);
    }
}
