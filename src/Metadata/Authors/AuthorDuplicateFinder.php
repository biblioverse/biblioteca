<?php

namespace App\Metadata\Authors;

use App\Entity\AuthorDuplicateDismissal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Author names that are probably the same person, and names that probably are not an author.
 *
 * @phpstan-type AuthorCount array{name: string, books: int}
 * @phpstan-type DuplicateGroup array{names: list<AuthorCount>, similarity: float}
 */
final readonly class AuthorDuplicateFinder
{
    /** Below this, names are too different to be proposed (1 = the same) */
    public const float SIMILARITY = 0.85;

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * @param array<int|string, int> $authors name => number of books (PHP makes numeric names integer keys)
     *
     * @return array{same: list<DuplicateGroup>, similar: list<DuplicateGroup>, problems: list<array{name: string, books: int, problem: string}>}
     */
    public function find(array $authors): array
    {
        $dismissed = array_flip(array_map(
            static fn (AuthorDuplicateDismissal $d): string => $d->getNamesKey(),
            $this->entityManager->getRepository(AuthorDuplicateDismissal::class)->findAll(),
        ));

        // Same key: the same name written differently
        /** @var array<int|string, list<AuthorCount>> $byKey */
        $byKey = [];
        foreach ($authors as $name => $books) {
            $byKey[AuthorNames::key((string) $name)][] = ['name' => (string) $name, 'books' => $books];
        }
        $same = [];
        foreach ($byKey as $key => $names) {
            if ($key !== '' && count($names) > 1) {
                $same[] = ['names' => $this->byBooks($names), 'similarity' => 1.0];
            }
        }

        // Close keys: typos, transliterations. Compared within blocks (first letters of a word) to stay fast.
        $blocks = [];
        foreach (array_keys($byKey) as $key) {
            foreach (array_unique(array_map(static fn (string $t): string => substr($t, 0, 2), explode(' ', (string) $key))) as $prefix) {
                if (strlen($prefix) === 2) {
                    $blocks[$prefix][] = (string) $key;
                }
            }
        }
        $pairs = [];
        foreach ($blocks as $keys) {
            $count = count($keys);
            for ($i = 0; $i < $count; ++$i) {
                for ($j = $i + 1; $j < $count; ++$j) {
                    [$a, $b] = [$keys[$i], $keys[$j]];
                    if (abs(strlen($a) - strlen($b)) > 3 || isset($pairs[$a."\n".$b]) || isset($pairs[$b."\n".$a])) {
                        continue;
                    }
                    $similarity = AuthorNames::similarity($a, $b);
                    if ($similarity >= self::SIMILARITY) {
                        $pairs[$a."\n".$b] = $similarity;
                    }
                }
            }
        }
        $similar = [];
        foreach ($pairs as $pair => $similarity) {
            [$a, $b] = explode("\n", $pair);
            $similar[] = ['names' => $this->byBooks([...$byKey[$a], ...$byKey[$b]]), 'similarity' => round($similarity, 2)];
        }
        usort($similar, static fn (array $x, array $y): int => $y['similarity'] <=> $x['similarity']);

        $problems = [];
        foreach ($authors as $name => $books) {
            $problem = AuthorNames::problem((string) $name);
            if ($problem !== null) {
                $problems[] = ['name' => (string) $name, 'books' => $books, 'problem' => $problem];
            }
        }

        $notDismissed = static fn (array $group): bool => !isset($dismissed[AuthorDuplicateDismissal::key(array_column($group['names'], 'name'))]);

        return [
            'same' => array_values(array_filter($same, $notDismissed)),
            'similar' => array_values(array_filter($similar, $notDismissed)),
            'problems' => $problems,
        ];
    }

    /**
     * @param list<AuthorCount> $names
     *
     * @return list<AuthorCount> the name with the most books first: the one to keep by default
     */
    private function byBooks(array $names): array
    {
        usort($names, static fn (array $a, array $b): int => [$b['books'], $a['name']] <=> [$a['books'], $b['name']]);

        return $names;
    }
}
