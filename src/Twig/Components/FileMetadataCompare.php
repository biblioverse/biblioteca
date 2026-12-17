<?php

namespace App\Twig\Components;

use App\Entity\Book;
use App\Metadata\FileMetadataComparison;
use App\Security\Voter\BookVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Librarians compare a book with the metadata of its file and take the file values they choose.
 */
#[AsLiveComponent]
class FileMetadataCompare extends AbstractController
{
    use DefaultActionTrait;
    use ComponentToolsTrait;

    #[LiveProp]
    public Book $book;

    /** @var list<string> */
    #[LiveProp(writable: true)]
    public array $selected = [];

    #[LiveProp]
    public bool $compared = false;

    /** @var array<string, array{current: string, file: string}> */
    public array $differences = [];

    public ?string $error = null;

    public function __construct(private readonly FileMetadataComparison $comparison, private readonly EntityManagerInterface $entityManager)
    {
    }

    #[LiveAction]
    public function compare(): void
    {
        $this->denyAccessUnlessGranted(BookVoter::EDIT, $this->book);
        $this->compared = true;
        $this->load();
        $this->selected = array_keys($this->differences);
    }

    #[LiveAction]
    public function apply(): void
    {
        $this->denyAccessUnlessGranted(BookVoter::EDIT, $this->book);
        $this->comparison->apply($this->book, $this->selected);
        $this->entityManager->flush();
        $this->addFlash('success', 'book.file-metadata.applied');
        $this->dispatchBrowserEvent('manager:flush');
    }

    /**
     * Differences are computed again on each render: they are not kept in the browser.
     */
    public function getRows(): array
    {
        if ($this->compared && $this->differences === [] && $this->error === null) {
            $this->load();
        }

        return $this->differences;
    }

    private function load(): void
    {
        try {
            $this->differences = $this->comparison->differences($this->book);
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
        }
    }
}
