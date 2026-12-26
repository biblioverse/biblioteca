<?php

namespace App\Twig\Components;

use App\Entity\Book;
use App\Security\Voter\BookVoter;
use App\Service\Search\BookBulkIndexer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\ValidatableComponentTrait;

#[AsLiveComponent(method: 'get')]
class InlineEditMultiple extends AbstractController
{
    use DefaultActionTrait;
    use ValidatableComponentTrait;
    use ComponentToolsTrait;

    /**
     * @var Book[]
     */
    #[LiveProp(updateFromParent: true)]
    public array $books;

    #[LiveProp(writable: true)]
    public array $fieldValue;

    #[LiveProp()]
    public bool $isEditing = false;

    #[LiveProp()]
    public string $field;

    public ?string $flashMessage = null;

    public function __construct(private readonly EntityManagerInterface $entityManager, private readonly BookBulkIndexer $bulkIndexer)
    {
    }

    #[LiveAction]
    public function activateEditing(): void
    {
        $this->isEditing = true;
    }

    /**
     * @throws \JsonException
     */
    #[LiveAction]
    #[LiveListener('submit')]
    public function save(): void
    {
        foreach ($this->books as $book) {
            $this->denyAccessUnlessGranted(BookVoter::EDIT, $book);
        }

        // The books are indexed by batches, not one request each
        $this->bulkIndexer->deferred(function (): void {
            foreach ($this->books as $book) {
                match ($this->field) {
                    'authors' => $book->setAuthors($this->fieldValue),
                    'tags' => $book->setTags($this->fieldValue),
                    'serie' => $book->setSerie(implode(',', $this->fieldValue)),
                    default => throw new \RuntimeException('Field not implemented for multiple edition'),
                };
            }
            $this->entityManager->flush();
        });
        $this->dispatchBrowserEvent('manager:flush');
        $this->isEditing = false;
        $this->flashMessage = 'books updated!';
    }
}
