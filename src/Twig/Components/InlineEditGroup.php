<?php

namespace App\Twig\Components;

use App\Entity\Book;
use App\Metadata\Authors\AuthorAliases;
use App\Metadata\Tags\TagEditor;
use App\Repository\BookRepository;
use App\Service\Search\BookBulkIndexer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\ValidatableComponentTrait;

#[AsLiveComponent(method: 'get')]
class InlineEditGroup extends AbstractController
{
    use DefaultActionTrait;
    use ValidatableComponentTrait;
    use ComponentToolsTrait;

    #[LiveProp()]
    public string $existingValue;

    #[LiveProp(writable: true)]
    public string $fieldValue;

    #[LiveProp()]
    public bool $isEditing = false;

    #[LiveProp()]
    public string $field;

    public ?string $flashMessage = null;

    public function __construct(private readonly BookRepository $bookRepository, private readonly EntityManagerInterface $entityManager, private readonly AuthorAliases $authorAliases, private readonly TagEditor $tagEditor, private readonly BookBulkIndexer $bulkIndexer)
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
    public function remove(): void
    {
        $this->fieldValue = '';
        $this->save();
    }

    /**
     * @throws \JsonException
     */
    #[LiveAction]
    public function save(): void
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        // The books are indexed by batches, not one request each
        $this->bulkIndexer->deferred(function (): void {
            $qb = $this->bookRepository->createQueryBuilder('book')
                ->select('book');
            $qb->andWhere('JSON_CONTAINS(lower(book.'.$this->field.'), :value)=1');
            $qb->setParameter('value', json_encode([strtolower($this->existingValue)], JSON_THROW_ON_ERROR));
            /** @var Book[] $books */
            $books = $qb->getQuery()->getResult();
            foreach ($books as $book) {
                switch ($this->field) {
                    case 'authors':
                        $book->removeAuthor($this->existingValue);
                        if ($this->fieldValue !== '') {
                            $book->addAuthor($this->fieldValue);
                        }
                        break;
                    case 'tags':
                        $book->removeTag($this->existingValue);
                        if ($this->fieldValue !== '') {
                            $book->addTag($this->fieldValue);
                        }
                        break;
                    default:
                        throw new \RuntimeException('Field not implemented for group edition');
                }
            }
            // A renamed author keeps their new name on the books added later with the former one
            if ($this->field === 'authors' && trim($this->fieldValue) !== '') {
                $this->authorAliases->remember([$this->existingValue], $this->fieldValue);
            }
            $this->entityManager->flush();
            if ($this->field === 'tags') {
                $this->tagEditor->merged([$this->existingValue], $this->fieldValue);
            }
        });
        $this->dispatchBrowserEvent('manager:flush');
        $this->isEditing = false;
        $this->flashMessage = ' book updated';
    }
}
