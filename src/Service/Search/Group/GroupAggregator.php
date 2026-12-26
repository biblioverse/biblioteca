<?php

namespace App\Service\Search\Group;

use App\Entity\Book;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * Builds the authors/series documents from the books table.
 *
 * @phpstan-type GroupDocument array{id: string, name: string, book_count: int, related: list<string>, cover: string, last_index?: float}
 */
class GroupAggregator
{
    private const int BATCH_SIZE = 2000;
    private const int MAX_RELATED = 5;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * @param list<string>|null $names only these groups, or all of them when null
     *
     * @return array<string, GroupDocument> documents keyed by group name
     */
    public function aggregate(GroupType $type, ?array $names = null): array
    {
        if ($names === []) {
            return [];
        }

        $groups = [];
        $lastId = 0;
        do {
            $qb = $this->entityManager->createQueryBuilder()
                ->select('b.id, b.authors, b.serie, b.serieIndex, b.imagePath, b.imageFilename')
                ->from(Book::class, 'b')
                ->where('b.id > :lastId')
                ->setParameter('lastId', $lastId)
                ->orderBy('b.id', 'ASC')
                ->setMaxResults(self::BATCH_SIZE);
            if ($names !== null) {
                $this->restrictToNames($qb, $type, $names);
            }

            /** @var list<array{id: int, authors: list<string>, serie: ?string, serieIndex: ?float, imagePath: ?string, imageFilename: ?string}> $rows */
            $rows = $qb->getQuery()->getArrayResult();
            foreach ($rows as $row) {
                $lastId = $row['id'];
                $this->addBook($groups, $type, $row, $names);
            }
        } while (count($rows) === self::BATCH_SIZE);

        return array_map(fn (array $group) => $this->toDocument($type, $group), $groups);
    }

    /**
     * @param list<string> $names
     */
    private function restrictToNames(QueryBuilder $qb, GroupType $type, array $names): void
    {
        if ($type === GroupType::Series) {
            $qb->andWhere('b.serie IN (:names)')->setParameter('names', $names);

            return;
        }

        $or = $qb->expr()->orX();
        foreach ($names as $i => $name) {
            $or->add(sprintf('JSON_CONTAINS(b.authors, :author%d) = 1', $i));
            $qb->setParameter('author'.$i, json_encode($name, JSON_THROW_ON_ERROR));
        }
        $qb->andWhere($or);
    }

    /**
     * @param array<string, array{name: string, count: int, related: array<string, int>, cover: string, coverRank: float, lastIndex: float}> $groups
     * @param array{id: int, authors: list<string>, serie: ?string, serieIndex: ?float, imagePath: ?string, imageFilename: ?string} $row
     * @param list<string>|null $names
     */
    private function addBook(array &$groups, GroupType $type, array $row, ?array $names): void
    {
        $serie = trim((string) $row['serie']);
        $authors = array_values(array_filter(array_map(trim(...), $row['authors']), static fn (string $a) => $a !== ''));
        $keys = $type === GroupType::Series ? ($serie === '' ? [] : [$serie]) : $authors;
        $related = $type === GroupType::Series ? $authors : ($serie === '' ? [] : [$serie]);
        $cover = $row['imageFilename'] !== null ? $row['imagePath'].$row['imageFilename'] : '';
        // Series: the cover of the first volume. Authors: the cover of their latest book.
        $coverRank = $type === GroupType::Series ? ($row['serieIndex'] ?? PHP_FLOAT_MAX) : (float) -$row['id'];

        foreach (array_unique($keys) as $name) {
            if ($names !== null && !in_array($name, $names, true)) {
                continue;
            }
            $group = $groups[$name] ?? ['name' => $name, 'count' => 0, 'related' => [], 'cover' => '', 'coverRank' => PHP_FLOAT_MAX, 'lastIndex' => 0.0];
            ++$group['count'];
            foreach ($related as $item) {
                $group['related'][$item] = ($group['related'][$item] ?? 0) + 1;
            }
            if ($cover !== '' && $coverRank < $group['coverRank']) {
                $group['cover'] = $cover;
                $group['coverRank'] = $coverRank;
            }
            $group['lastIndex'] = max($group['lastIndex'], (float) $row['serieIndex']);
            $groups[$name] = $group;
        }
    }

    /**
     * @param array{name: string, count: int, related: array<string, int>, cover: string, coverRank: float, lastIndex: float} $group
     *
     * @return GroupDocument
     */
    private function toDocument(GroupType $type, array $group): array
    {
        arsort($group['related']);
        $document = [
            'id' => $type->documentId($group['name']),
            'name' => $group['name'],
            'book_count' => $group['count'],
            'related' => array_map(strval(...), array_slice(array_keys($group['related']), 0, self::MAX_RELATED)),
            'cover' => $group['cover'],
        ];
        if ($type === GroupType::Series) {
            $document['last_index'] = $group['lastIndex'];
        }

        return $document;
    }
}
