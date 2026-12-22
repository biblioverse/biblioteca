<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\User;
use App\Enum\ReadingList;
use App\Enum\ReadStatus;
use App\Repository\BookRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * When a book of a series is finished, the next unread one goes to the reading list.
 */
readonly class SeriesReadingListService
{
    public function __construct(
        private BookRepository $bookRepository,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Call it when the user's status for the book changes to finished. The caller flushes.
     *
     * @return Book|null the book added to the reading list
     */
    public function queueNextInSerie(Book $finishedBook, User $user): ?Book
    {
        $serie = $finishedBook->getSerie();
        $serieIndex = $finishedBook->getSerieIndex();
        if ($serie === null || trim($serie) === '' || $serieIndex === null) {
            return null;
        }

        foreach ($this->bookRepository->findNextInSerie($serie, $serieIndex, $user) as $book) {
            $interaction = $book->getLastInteraction($user);

            // Already read, or the user does not want it: look at the following one
            if ($interaction instanceof BookInteraction && (
                $interaction->getReadStatus() === ReadStatus::Finished
                || $interaction->getReadingList() === ReadingList::Ignored
            )) {
                continue;
            }

            // Already being read or already in the reading list: nothing to do
            if ($interaction instanceof BookInteraction && (
                $interaction->getReadStatus() === ReadStatus::Started
                || $interaction->getReadingList() === ReadingList::ToRead
            )) {
                return null;
            }

            if (!$interaction instanceof BookInteraction) {
                $interaction = new BookInteraction();
                $interaction->setBook($book);
                $interaction->setUser($user);
                $book->addBookInteraction($interaction);
                $this->entityManager->persist($interaction);
            }
            $interaction->setReadingList(ReadingList::ToRead);

            return $book;
        }

        return null;
    }
}
