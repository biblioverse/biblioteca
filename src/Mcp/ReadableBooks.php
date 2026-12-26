<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Entity\Book;
use App\Entity\User;
use App\Metadata\Tags\TagCatalog;
use App\Repository\BookRepository;
use App\Security\BookAccess;
use App\Security\Voter\BookVoter;
use Doctrine\ORM\QueryBuilder;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The books the owner of the token may see: tools never read, list or change another one. Only administrators change
 * them, as on the web.
 *
 * @phpstan-import-type Entry from TagCatalog
 */
final readonly class ReadableBooks
{
    public function __construct(
        private BookRepository $bookRepository,
        private BookAccess $bookAccess,
        private Security $security,
    ) {
    }

    /**
     * @throws ToolCallException the same error for an unknown and a hidden book, so that hidden books cannot be guessed
     */
    public function get(int $id): Book
    {
        $book = $this->bookRepository->find($id);
        if (!$book instanceof Book || !$this->bookAccess->allows($this->user(), $book)) {
            throw new ToolCallException(sprintf('No book with id %d.', $id));
        }

        return $book;
    }

    /**
     * @throws ToolCallException when the user may not see the book, or not edit it
     */
    public function editable(int $id): Book
    {
        $book = $this->get($id);
        if (!$this->security->isGranted(BookVoter::EDIT, $book)) {
            throw new ToolCallException('Only an administrator can change books.');
        }

        return $book;
    }

    /**
     * @param list<string> $used tags of the books the user may see
     *
     * @return array<int|string, Entry>
     */
    public function catalogTags(array $used): array
    {
        return $this->bookAccess->catalogTags($this->user(), $used);
    }

    public function restrict(QueryBuilder $queryBuilder, string $alias): void
    {
        $this->bookAccess->restrict($queryBuilder, $alias, $this->user());
    }

    private function user(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }
}
