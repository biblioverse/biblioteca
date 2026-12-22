<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Entity\Book;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Shared by the tools that change many books at once: admins only, and a short answer.
 */
trait LibraryWideChange
{
    private const int LISTED_BOOKS = 50;

    private function requireAdmin(Security $security): void
    {
        if (!$security->isGranted('ROLE_ADMIN')) {
            throw new ToolCallException('Only an administrator can change the whole library at once. Change the books one by one instead.');
        }
    }

    /**
     * @param list<Book> $books
     *
     * @return array{dry_run: bool, book_count: int, books: list<array{id: ?int, title: string}>}
     */
    private function report(array $books, bool $dryRun): array
    {
        return [
            'dry_run' => $dryRun,
            'book_count' => count($books),
            'books' => array_map(static fn (Book $b) => ['id' => $b->getId(), 'title' => $b->getTitle()], array_slice($books, 0, self::LISTED_BOOKS)),
        ];
    }
}
