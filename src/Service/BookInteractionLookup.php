<?php

namespace App\Service;

use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The interaction of a user with books shown in lists, without one query per book: the first lookup loads the
 * user's interactions with every book already loaded by Doctrine (the books of the page) in one query.
 */
final class BookInteractionLookup implements ResetInterface
{
    /** @var array<int, BookInteraction|null> by book id */
    private array $interactions = [];
    private ?int $userId = null;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function forBook(Book $book, User $user): ?BookInteraction
    {
        $bookId = $book->getId();
        $collection = $book->getBookInteractions();
        // New book, or interactions already loaded (and maybe changed in this request): ask the book
        if ($bookId === null || !$collection instanceof PersistentCollection || $collection->isInitialized()) {
            return $book->getLastInteraction($user);
        }

        if ($this->userId !== $user->getId()) {
            $this->reset();
            $this->userId = $user->getId();
        }
        if (!array_key_exists($bookId, $this->interactions)) {
            $this->load($user, $bookId);
        }

        return $this->interactions[$bookId];
    }

    #[\Override]
    public function reset(): void
    {
        $this->interactions = [];
        $this->userId = null;
    }

    private function load(User $user, int $bookId): void
    {
        $bookIds = [$bookId => true];
        foreach ($this->entityManager->getUnitOfWork()->getIdentityMap()[Book::class] ?? [] as $managed) {
            if ($managed instanceof Book && $managed->getId() !== null && !array_key_exists($managed->getId(), $this->interactions)) {
                $bookIds[$managed->getId()] = true;
            }
        }
        $bookIds = array_keys($bookIds);

        /** @var list<BookInteraction> $found */
        $found = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(BookInteraction::class, 'i')
            ->where('i.user = :user')
            ->andWhere('i.book IN (:books)')
            ->setParameter('user', $user)
            ->setParameter('books', $bookIds)
            ->orderBy('i.updated', 'ASC')
            ->addOrderBy('i.id', 'ASC')
            ->getQuery()
            ->getResult();

        foreach ($bookIds as $id) {
            $this->interactions[$id] = null;
        }
        // Same choice as Book::getLastInteraction(): the first interaction of the user
        foreach ($found as $interaction) {
            $id = $interaction->getBook()->getId();
            if ($id !== null && !$this->interactions[$id] instanceof BookInteraction) {
                $this->interactions[$id] = $interaction;
            }
        }
    }
}
