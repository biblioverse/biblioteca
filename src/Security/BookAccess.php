<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Book;
use App\Entity\Tag;
use App\Entity\User;
use App\Metadata\Tags\TagCatalog;
use Doctrine\ORM\QueryBuilder;

/**
 * Which books a reader may see. A reader may be limited to some libraries (User::getAllowedLibraries()), and to some
 * tags, or both: a reader limited to some tags (User::getAllowedTags()) only sees the books with one of
 * them or one of their sub-tags, and, when set, the books without any tag of a kind (User::getAllowedWithoutKind()).
 * Applied to the search (filterBy()), to the database queries (restrict()), to a single book (allows()) and to the
 * names of the tags (catalogTags()).
 *
 * @phpstan-import-type Entry from TagCatalog
 */
class BookAccess
{
    private int $parameter = 0;

    public function __construct(private readonly TagCatalog $catalog)
    {
    }

    public function allows(?User $user, Book $book): bool
    {
        if (!$user instanceof User || !$user->isLimited()) {
            return true;
        }
        // A book without library is only for the readers of every library
        if ($user->getAllowedLibraries() !== [] && !in_array($book->getLibrary()?->getId(), $user->getAllowedLibraries(), true)) {
            return false;
        }
        if ($user->getAllowedTags() === []) {
            return true;
        }
        $tags = $book->getTags() ?? [];
        $paths = array_flip(array_map(Tag::key(...), $this->catalog->paths($tags)));
        foreach ($user->getAllowedTags() as $allowed) {
            if (isset($paths[Tag::key($allowed)])) {
                return true;
            }
        }
        $kind = $this->withoutKind($user);

        return $kind !== null && !in_array((string) $kind, $this->catalog->kindIds($tags), true);
    }

    /**
     * Search filter (Typesense) of the books the user may see, null when they may see every book.
     *
     * @param bool $withKinds false for an index built before tag_kinds existed: the books without a tag of the kind are not found then
     */
    public function filterBy(?User $user, bool $withKinds = true): ?string
    {
        if (!$user instanceof User || !$user->isLimited()) {
            return null;
        }
        $libraries = $user->getAllowedLibraries() === [] ? null : sprintf('library_id:=[%s]', implode(',', array_map(static fn (int $id): string => '`'.$id.'`', $user->getAllowedLibraries())));
        if ($user->getAllowedTags() === []) {
            return $libraries;
        }
        $filter = sprintf('tag_paths:=[%s]', implode(',', array_map(static fn (string $tag): string => '`'.str_replace('`', '', $tag).'`', $user->getAllowedTags())));
        $kind = $this->withoutKind($user);
        if ($withKinds && $kind !== null) {
            $filter = sprintf('(%s || tag_kinds:!=[`%d`])', $filter, $kind);
        }

        return $libraries === null ? $filter : $libraries.' && '.$filter;
    }

    /**
     * Limits a query on books (alias $alias) to the books the user may see.
     */
    public function restrict(QueryBuilder $queryBuilder, string $alias, ?User $user): void
    {
        if (!$user instanceof User || !$user->isLimited()) {
            return;
        }
        if ($user->getAllowedLibraries() !== []) {
            $parameter = 'access_libraries_'.$this->parameter++;
            $queryBuilder->andWhere(sprintf('IDENTITY(%s.library) IN (:%s)', $alias, $parameter))->setParameter($parameter, $user->getAllowedLibraries());
        }
        if ($user->getAllowedTags() === []) {
            return;
        }
        $allowed = [];
        foreach ($user->getAllowedTags() as $tag) {
            $allowed[] = $this->catalog->get($tag)['name'] ?? $tag;
            array_push($allowed, ...$this->catalog->descendants($tag));
        }
        $conditions = [$this->containsAny($queryBuilder, $alias, $allowed)];
        $kind = $this->withoutKind($user);
        if ($kind !== null) {
            $ofKind = $this->catalog->tagsOfKind($kind);
            // No tag of the kind known yet: every book is without one
            if ($ofKind === []) {
                return;
            }
            $conditions[] = sprintf('NOT (%s)', $this->containsAny($queryBuilder, $alias, $ofKind));
        }
        $queryBuilder->andWhere(implode(' OR ', array_map(static fn (string $condition): string => '('.$condition.')', $conditions)));
    }

    /**
     * The tags of the catalog a user may know of. The names of the others tell a limited reader about the books hidden
     * from them: they only get the tags of the books they may see, and the parents of these tags.
     *
     * @param list<string> $used tags of the books the user may see
     *
     * @return array<int|string, Entry> by key (numeric tags become int keys)
     */
    public function catalogTags(?User $user, array $used): array
    {
        $tags = $this->catalog->all();
        if (!$user instanceof User || !$user->isLimited()) {
            return $tags;
        }

        return array_intersect_key($tags, array_flip(array_map(Tag::key(...), $this->catalog->paths($used))));
    }

    private function withoutKind(User $user): ?int
    {
        $kind = $user->getAllowedWithoutKind();

        return $kind !== null && $this->catalog->kind($kind) !== null ? $kind : null;
    }

    /**
     * Books having one of the tags. Tags are compared as saved and in lower case (older books may have another case).
     *
     * @param list<string> $tags
     */
    private function containsAny(QueryBuilder $queryBuilder, string $alias, array $tags): string
    {
        $clauses = [];
        foreach (array_unique($tags) as $tag) {
            $exact = 'access_tag_'.$this->parameter++;
            $lower = 'access_tag_'.$this->parameter++;
            $queryBuilder->setParameter($exact, json_encode([$tag], JSON_THROW_ON_ERROR));
            $queryBuilder->setParameter($lower, json_encode([mb_strtolower($tag)], JSON_THROW_ON_ERROR));
            $clauses[] = sprintf('COALESCE(JSON_CONTAINS(%1$s.tags, :%2$s), 0) = 1 OR COALESCE(JSON_CONTAINS(LOWER(%1$s.tags), :%3$s), 0) = 1', $alias, $exact, $lower);
        }

        return $clauses === [] ? '1 = 0' : implode(' OR ', $clauses);
    }
}
