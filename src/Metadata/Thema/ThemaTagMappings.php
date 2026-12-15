<?php

namespace App\Metadata\Thema;

use App\Entity\Book;
use App\Entity\ThemaTagMapping;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Tags mapped to Thema codes: applied to the books of the tag, by batches, and to books saved later with it.
 */
final class ThemaTagMappings implements ResetInterface
{
    public const int BATCH = 200;

    /** @var array<string, ThemaTagMapping>|null by tag key */
    private ?array $mappings = null;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function get(string $tag): ?ThemaTagMapping
    {
        return $this->all()[ThemaTagMapping::key($tag)] ?? null;
    }

    /**
     * @return array<string, ThemaTagMapping>
     */
    public function all(): array
    {
        if ($this->mappings === null) {
            $this->mappings = [];
            foreach ($this->entityManager->getRepository(ThemaTagMapping::class)->findAll() as $mapping) {
                $this->mappings[$mapping->getTagKey()] = $mapping;
            }
        }

        return $this->mappings;
    }

    /**
     * @param list<string> $codes
     */
    public function save(string $tag, array $codes, bool $removeTag): ThemaTagMapping
    {
        $mapping = $this->get($tag);
        if (!$mapping instanceof ThemaTagMapping) {
            $mapping = new ThemaTagMapping($tag, $codes, $removeTag);
            $this->entityManager->persist($mapping);
        } else {
            $mapping->setCodes($codes);
            $mapping->setRemoveTag($removeTag);
        }
        $this->entityManager->flush();
        $this->mappings = null;

        return $mapping;
    }

    /**
     * Gives a book the codes of its mapped tags (codes are added, never removed). Returns whether the book changed.
     */
    public function applyTo(Book $book): bool
    {
        $codes = $book->getThema();
        $tags = $book->getTags() ?? [];
        foreach ($tags as $tag) {
            $mapping = $this->get($tag);
            if (!$mapping instanceof ThemaTagMapping) {
                continue;
            }
            $codes = [...$codes, ...$mapping->getCodes()];
            if ($mapping->isRemoveTag()) {
                $tags = array_values(array_filter($tags, static fn (string $t): bool => ThemaTagMapping::key($t) !== $mapping->getTagKey()));
            }
        }
        $before = [$book->getThema(), $book->getTags() ?? []];
        $book->setThema($codes);
        $book->setTags($tags === [] ? null : $tags);

        return $before !== [$book->getThema(), $book->getTags() ?? []];
    }

    /**
     * Applies a tag's mapping to the next books of the tag that need it.
     *
     * @return array{changed: int, remaining: int}
     */
    public function applyNext(string $tag): array
    {
        $mapping = $this->get($tag);
        if (!$mapping instanceof ThemaTagMapping) {
            return ['changed' => 0, 'remaining' => 0];
        }
        $ids = $this->pendingIds($mapping);
        $changed = 0;
        foreach ($this->entityManager->getRepository(Book::class)->findBy(['id' => array_slice($ids, 0, self::BATCH)]) as $book) {
            if ($this->applyTo($book)) {
                ++$changed;
            }
        }
        $this->entityManager->flush();

        return ['changed' => $changed, 'remaining' => max(0, count($ids) - self::BATCH)];
    }

    /**
     * The books of the tag without all its codes (or still with the tag, when it is to be removed).
     *
     * @return list<int>
     */
    public function pendingIds(ThemaTagMapping $mapping): array
    {
        // Matched in PHP, without case: JSON functions miss uppercase accented letters, stored escaped
        /** @var list<array{id: int, tags: array<string>|null, thema: array<string>|null}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('book.id', 'book.tags', 'book.thema')
            ->from(Book::class, 'book')
            ->where('book.tags IS NOT NULL')
            ->getQuery()
            ->getArrayResult();

        $ids = [];
        foreach ($rows as $row) {
            $hasTag = false;
            foreach ($row['tags'] ?? [] as $tag) {
                if (ThemaTagMapping::key($tag) === $mapping->getTagKey()) {
                    $hasTag = true;
                    break;
                }
            }
            if ($hasTag && ($mapping->isRemoveTag() || array_diff($mapping->getCodes(), $row['thema'] ?? []) !== [])) {
                $ids[] = $row['id'];
            }
        }

        return $ids;
    }

    #[\Override]
    public function reset(): void
    {
        $this->mappings = null;
    }
}
