<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Entity\Book;
use App\Entity\User;
use App\Repository\BookRepository;
use App\Service\Search\BookBulkIndexer;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;

class SetVerifiedTool
{
    public const int MAX_BOOKS = 100;

    public function __construct(
        private readonly BookRepository $bookRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly BookBulkIndexer $bulkIndexer,
        private readonly Security $security,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<int> $bookIds
     *
     * @return array{verified: bool, changed: list<array{id: int, title: string}>, unchanged: list<int>, not_found: list<int>}
     */
    #[McpTool(
        name: 'set_verified',
        description: 'Mark books as verified by a librarian (or not verified again). Only mark a book once its metadata was checked and is right: title, authors, series and position, tags and summary. Verified books are left alone by the other tools unless asked. Up to 100 books at once. Administrators only.',
    )]
    public function __invoke(
        #[Schema(description: 'Ids of the books', items: ['type' => 'integer'], minItems: 1, maxItems: self::MAX_BOOKS)]
        array $bookIds,
        #[Schema(description: 'false marks the books as not verified again')]
        bool $verified = true,
    ): array {
        if (!$this->security->isGranted('ROLE_ADMIN')) {
            throw new ToolCallException('Only an administrator can mark books as verified.');
        }
        $ids = array_values(array_unique(array_map(intval(...), array_slice(array_filter($bookIds, is_numeric(...)), 0, self::MAX_BOOKS))));
        $result = ['verified' => $verified, 'changed' => [], 'unchanged' => [], 'not_found' => []];

        // Indexed by batches at the end, not one request each
        $this->bulkIndexer->deferred(function () use ($ids, $verified, &$result): void {
            $books = [];
            foreach ($this->bookRepository->findBy(['id' => $ids]) as $book) {
                $books[(int) $book->getId()] = $book;
            }
            foreach ($ids as $id) {
                $book = $books[$id] ?? null;
                if (!$book instanceof Book) {
                    $result['not_found'][] = $id;
                } elseif ($book->isVerified() === $verified) {
                    $result['unchanged'][] = $id;
                } else {
                    $book->setVerified($verified);
                    $result['changed'][] = ['id' => $id, 'title' => $book->getTitle()];
                }
            }
            $this->entityManager->flush();
        });

        $user = $this->security->getUser();
        $this->logger->notice('Books marked as {state} through MCP by {user}: {ids}', [
            'state' => $verified ? 'verified' : 'not verified',
            'user' => $user instanceof User ? $user->getUserIdentifier() : 'unknown',
            'ids' => implode(', ', array_column($result['changed'], 'id')),
        ]);

        return $result;
    }
}
