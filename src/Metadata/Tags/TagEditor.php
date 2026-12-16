<?php

declare(strict_types=1);

namespace App\Metadata\Tags;

use App\Entity\Book;
use App\Entity\Tag;
use App\Entity\TagKind;
use Biblioverse\TypesenseBundle\Indexer\IndexerInterface;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Changes the tag catalog (kinds, nesting) and re-indexes the books whose tags it changes.
 */
class TagEditor
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TagCatalog $catalog,
        private readonly IndexerInterface $indexer,
    ) {
    }

    public function find(string $name): ?Tag
    {
        return $this->entityManager->getRepository(Tag::class)->findOneBy(['nameKey' => Tag::key(Book::normalizeTag($name))]);
    }

    public function findOrCreate(string $name): Tag
    {
        $tag = $this->find($name);
        if (!$tag instanceof Tag) {
            $tag = new Tag($name);
            $this->entityManager->persist($tag);
        }

        return $tag;
    }

    /**
     * Gives a tag its kind and parent (null: none; the parent is created if needed). A sub-tag takes the kind of its parent,
     * and passes its kind on to its own sub-tags.
     *
     * @throws \InvalidArgumentException when the parent is the tag or one of its sub-tags
     */
    public function assign(string $name, ?TagKind $kind, ?string $parentName): Tag
    {
        $tag = $this->findOrCreate($name);
        $previousParent = $tag->getParent()?->getName();
        $parent = null;
        if ($parentName !== null && trim($parentName) !== '') {
            $parentKey = Tag::key(Book::normalizeTag($parentName));
            if ($parentKey === $tag->getNameKey() || in_array($parentKey, array_map(Tag::key(...), $this->catalog->descendants($tag->getName())), true)) {
                throw new \InvalidArgumentException(sprintf('"%s" cannot be nested under itself or one of its sub-tags.', $parentName));
            }
            $parent = $this->findOrCreate($parentName);
            if (!$parent->getKind() instanceof TagKind) {
                $parent->setKind($kind);
            }
            $kind = $parent->getKind();
        }
        $tag->setParent($parent);
        $tag->setKind($kind);
        $this->entityManager->flush();
        $this->catalog->reset();
        foreach ($this->catalog->descendants($tag->getName()) as $descendant) {
            $this->find($descendant)?->setKind($kind);
        }
        $this->entityManager->flush();
        $this->catalog->reset();

        $this->reindex(array_values(array_filter([$tag->getName(), $previousParent, $parent?->getName()], is_string(...))));

        return $tag;
    }

    /**
     * Forgets a tag: its sub-tags move up to its parent. Books keep the tag.
     */
    public function delete(string $name): void
    {
        $tag = $this->find($name);
        if (!$tag instanceof Tag) {
            return;
        }
        $parent = $tag->getParent();
        $affected = [$tag->getName(), ...$this->catalog->children($tag->getName())];
        foreach ($this->entityManager->getRepository(Tag::class)->findBy(['parent' => $tag]) as $child) {
            $child->setParent($parent);
        }
        $this->entityManager->remove($tag);
        $this->entityManager->flush();
        $this->catalog->reset();
        $this->reindex(array_values(array_filter([...$affected, $parent?->getName()], is_string(...))));
    }

    /**
     * Tags merged or renamed on the books: the kept tag keeps (or takes over) what the library knew of them.
     *
     * @param list<string> $tags
     */
    public function merged(array $tags, ?string $into): void
    {
        // Removed from the books: a parent tag is still a parent, keep what is known
        if ($into === null || trim($into) === '') {
            return;
        }
        $rows = array_values(array_filter(array_map($this->find(...), $tags)));
        if ($rows === []) {
            return;
        }
        $target = $this->find($into);
        if (!$target instanceof Tag) {
            $target = array_shift($rows);
            $target->setName($into);
        }
        foreach ($rows as $row) {
            if ($row === $target) {
                continue;
            }
            foreach ($this->entityManager->getRepository(Tag::class)->findBy(['parent' => $row]) as $child) {
                $child->setParent($target === $child ? null : $target);
            }
            if ($target->getKind() === null) {
                $target->setKind($row->getKind());
            }
            $this->entityManager->remove($row);
        }
        $this->entityManager->flush();
        $this->catalog->reset();
        $this->reindex([$target->getName()]);
    }

    /**
     * Kinds deleted: their tags become unsorted.
     */
    public function deleteKind(TagKind $kind): void
    {
        $names = array_map(static fn (Tag $tag): string => $tag->getName(), $this->entityManager->getRepository(Tag::class)->findBy(['kind' => $kind]));
        $this->entityManager->remove($kind);
        $this->entityManager->flush();
        $this->catalog->reset();
        $this->reindex($names);
    }

    /**
     * Re-indexes the books tagged with these tags or one of their sub-tags.
     *
     * @param list<string> $tags
     *
     * @return int the number of books re-indexed
     */
    public function reindex(array $tags): int
    {
        $keys = [];
        foreach ($tags as $tag) {
            $keys[Tag::key($tag)] = true;
            foreach ($this->catalog->descendants($tag) as $descendant) {
                $keys[Tag::key($descendant)] = true;
            }
        }
        if ($keys === []) {
            return 0;
        }
        /** @var list<array{id: int, tags: array<string>|null}> $rows */
        $rows = $this->entityManager->createQueryBuilder()->select('b.id', 'b.tags')->from(Book::class, 'b')->where('b.tags IS NOT NULL')->getQuery()->getArrayResult();
        $ids = [];
        foreach ($rows as $row) {
            foreach ($row['tags'] ?? [] as $bookTag) {
                if (isset($keys[Tag::key($bookTag)])) {
                    $ids[] = $row['id'];
                    break;
                }
            }
        }
        foreach (array_chunk($ids, self::BATCH_SIZE) as $batch) {
            foreach ($this->entityManager->getRepository(Book::class)->findBy(['id' => $batch]) as $book) {
                $this->indexer->indexEntity($book);
            }
        }

        return count($ids);
    }
}
