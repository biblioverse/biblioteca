<?php

namespace App\Service;

use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\User;
use App\Enum\ReadStatus;
use App\Service\BookFiles\PdfDocument;
use App\Service\BookFiles\SafeEbook;
use Doctrine\ORM\EntityManagerInterface;
use Kiwilan\Ebook\Ebook;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

class BookProgressionService
{
    public function __construct(
        private readonly BookFileSystemManagerInterface $fileSystemManager,
        private readonly LoggerInterface $logger,
        private readonly EntityManagerInterface $em,
        private readonly SeriesReadingListService $seriesReadingListService,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return float|null Progression between 0 and 1 or null if the total number of pages of a book is unknown
     */
    public function getProgression(Book $book, User $user): ?float
    {
        // Read from book entity (null > 0 is falsy)
        $readPages = $book->getLastInteraction($user)?->getReadPages();
        if ($readPages === null) {
            return null; // Do not read the file (or download it from a remote library) for nothing
        }
        $nbPages = $this->processPageNumber($book);
        if ($nbPages === null || $nbPages === 0) {
            return null;
        }

        return $readPages / $nbPages;
    }

    /**
     * @param float|null $progress Percentage between 0 and 1
     * @param \DateTimeImmutable|null $finishedAt When the book was finished, if it is now: today when unknown or in the future
     * @return $this
     */
    public function setProgression(Book $book, User $user, ?float $progress, ?\DateTimeImmutable $finishedAt = null): self
    {
        if ($progress === null) {
            $interaction = $book->getLastInteraction($user);
            if (!$interaction instanceof BookInteraction) {
                $interaction = new BookInteraction();
                $interaction->setBook($book);
                $interaction->setUser($user);
                $book->addBookInteraction($interaction);
                $this->em->persist($interaction);
            }
            $interaction->setReadPages(null);
            $interaction->setReadStatus(ReadStatus::NotStarted);

            return $this;
        }

        if ($progress < 0 || $progress > 1) {
            throw new \InvalidArgumentException('Progress must be between 0 and 1');
        }
        $nbPages = $this->processPageNumber($book);
        if ($nbPages === null) {
            return $this;
        }

        $readPages = $nbPages * $progress;
        $interaction = $book->getLastInteraction($user);
        if (!$interaction instanceof BookInteraction) {
            $interaction = new BookInteraction();
            $interaction->setBook($book);
            $interaction->setUser($user);
            $this->em->persist($interaction);
            $book->addBookInteraction($interaction);
        }
        $interaction->setReadPages((int) $readPages);
        if ($progress >= 1.0) {
            if ($interaction->getReadStatus() !== ReadStatus::Finished) {
                $this->seriesReadingListService->queueNextInSerie($book, $user);
                $interaction->setFinishedDate($this->finishedDate($finishedAt));
            }
            $interaction->setReadStatus(ReadStatus::Finished);
        } else {
            $interaction->setReadStatus(ReadStatus::Started);
        }

        return $this;
    }

    private function finishedDate(?\DateTimeImmutable $finishedAt): \DateTimeImmutable
    {
        $now = $this->clock->now();
        if (!$finishedAt instanceof \DateTimeImmutable || $finishedAt > $now) {
            return $now;
        }

        // Only the day is stored: it must be the one of the server's timezone
        return $finishedAt->setTimezone($now->getTimezone());
    }

    public function flush(): self
    {
        $this->em->flush();

        return $this;
    }

    public function processPageNumber(Book $book, bool $force = false): ?int
    {
        // Read from book entity (null > 0 is falsy)
        if ($book->getPageNumber() > 0 && $force === false) {
            return $book->getPageNumber();
        }

        // Read from the file
        try {
            $file = $this->fileSystemManager->getBookFile($book);
            if (PdfDocument::supports($file)) {
                $count = PdfDocument::open($file)->pageCount();
                $book->setPageNumber($count);

                return $count;
            }
            $ebook = SafeEbook::read($file->getRealPath());
            if ($ebook instanceof Ebook) {
                $count = $ebook->getPagesCount();
                $book->setPageNumber($count);

                return $count;
            }

            return null;
        } catch (\Exception $e) {
            $this->logger->error('Error counting book pages', ['exception' => $e]);

            return null;
        }
    }
}
