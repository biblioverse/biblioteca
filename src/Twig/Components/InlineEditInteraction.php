<?php

namespace App\Twig\Components;

use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\Shelf;
use App\Entity\User;
use App\Enum\ReadingList;
use App\Enum\ReadStatus;
use App\Form\InlineInteractionType;
use App\Service\BookArchiver;
use App\Service\SeriesReadingListService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\ValidatableComponentTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

#[AsLiveComponent(method: 'get')]
class InlineEditInteraction extends AbstractController
{
    use DefaultActionTrait;
    use ValidatableComponentTrait;
    use ComponentWithFormTrait;
    use ComponentToolsTrait;

    #[LiveProp(writable: true)]
    public ?BookInteraction $interaction = null;

    #[LiveProp(writable: true, format: 'Y-m-d')]
    public ?\DateTime $finished = null;

    #[LiveProp()]
    public Book $book;

    /** 'menu' (a dropdown, in lists) or 'panel' (visible controls, on the book page) */
    #[LiveProp()]
    public string $layout = 'menu';

    public ?string $flashMessage = null;
    public ?array $shelves = null;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private FormFactoryInterface $formFactory,
        private Security $security,
        private BookArchiver $bookArchiver,
        private SeriesReadingListService $seriesReadingListService,
    ) {
    }

    private function getCurrentUser(): User
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new \RuntimeException('User not found');
        }

        return $user;
    }

    private function getUserShelves(): array
    {
        $shelves = $this->getCurrentUser()->getShelves()->toArray();

        return array_filter($shelves, static fn ($item) => $item->getQueryString() === null);
    }

    /**
     * A static shelf of the current user (the id comes from the browser).
     */
    private function findUserShelf(int $id): Shelf
    {
        $shelf = $this->entityManager->getRepository(Shelf::class)->find($id);
        if (!$shelf instanceof Shelf || $shelf->getUser() !== $this->getCurrentUser() || $shelf->isDynamic()) {
            throw $this->createNotFoundException('Shelf not found');
        }

        return $shelf;
    }

    #[PostMount]
    public function postMount(): void
    {
        $this->interaction = $this->getOrCreateInteraction();
        $this->shelves = $this->getUserShelves();
    }

    #[\Override]
    protected function instantiateForm(): FormInterface
    {
        return $this->formFactory->createNamed(uniqid('interactionform-', false), InlineInteractionType::class, $this->getOrCreateInteraction(), ['method' => 'POST']);
    }

    private function getOrCreateInteraction(): BookInteraction
    {
        $interaction = $this->entityManager->getRepository(BookInteraction::class)->findOneBy(['book' => $this->book, 'user' => $this->getCurrentUser()]);
        if (!$interaction instanceof BookInteraction) {
            $interaction = new BookInteraction();
            $interaction->setUser($this->getCurrentUser());
            $interaction->setBook($this->book);
            $interaction->setReadPages(0);
            $interaction->setFinishedDate(null);
        }

        $this->interaction = $interaction;

        return $interaction;
    }

    #[LiveAction]
    public function toggleReadStatus(#[LiveArg] string $value): void
    {
        $interaction = $this->getOrCreateInteraction();

        $readStatus = ReadStatus::tryFrom($value);
        if ($readStatus === ReadStatus::Finished && $interaction->getReadStatus() !== ReadStatus::Finished) {
            $this->seriesReadingListService->queueNextInSerie($this->book, $this->getCurrentUser());
        }
        match ($readStatus) {
            null => $interaction->setReadStatus(ReadStatus::NotStarted),
            default => $interaction->setReadStatus($readStatus),
        };

        if ($readStatus === ReadStatus::Finished) {
            $interaction->setFinishedDate(new \DateTimeImmutable());
        }

        $this->book->setUpdated(new \DateTimeImmutable('now'));
        $this->entityManager->persist($this->book);
        $this->entityManager->persist($interaction);
        $this->entityManager->flush();
        $this->interaction = $interaction;

        $this->flashMessage = 'inlineeditinteraction.flash.readstatus';

        $this->refreshList();
    }

    #[LiveAction]
    public function toggleReadingList(#[LiveArg] string $value): void
    {
        $interaction = $this->getOrCreateInteraction();

        $readingList = ReadingList::tryFrom($value);
        match ($readingList) {
            null => $interaction->setReadingList(ReadingList::NotDefined),
            default => $interaction->setReadingList($readingList),
        };

        $this->entityManager->persist($interaction);

        $this->book->setUpdated(new \DateTimeImmutable('now'));
        $this->entityManager->persist($this->book);
        $this->entityManager->flush();
        $this->interaction = $interaction;

        $this->flashMessage = 'inlineeditinteraction.flash.readinglist';

        $this->refreshList();
    }

    #[LiveAction]
    public function addToShelf(#[LiveArg] int $shelf): void
    {
        $shelf = $this->findUserShelf($shelf);

        $this->book->addShelf($shelf);

        $this->entityManager->flush();

        $this->bookArchiver->unArchiveBookFromShelf($shelf, $this->book);

        $this->flashMessage = 'inlineeditinteraction.flash.shelf';

        $this->refreshList();
    }

    #[LiveAction]
    public function removeFromShelf(#[LiveArg] int $shelf): void
    {
        $shelf = $this->findUserShelf($shelf);

        $this->book->removeShelf($shelf);

        $this->entityManager->flush();

        $this->bookArchiver->archiveBookFromShelf($shelf, $this->book);

        $this->flashMessage = 'inlineeditinteraction.flash.unshelf';

        $this->refreshList();
    }

    #[LiveAction]
    public function saveInteraction(): void
    {
        $this->submitForm();

        $interaction = $this->getForm()->getData();

        if (!$interaction instanceof BookInteraction) {
            throw new \RuntimeException('Invalid data');
        }

        $this->entityManager->persist($interaction);
        $this->book->setUpdated(new \DateTimeImmutable('now'));
        $this->entityManager->persist($this->book);
        $this->entityManager->flush();
        $this->flashMessage = 'inlineeditinteraction.flash.saveInteraction';

        $this->dispatchBrowserEvent('interaction:saved');
        $this->refreshList();
    }

    #[LiveAction]
    public function changeRating(#[LiveArg] int $value): void
    {
        $interaction = $this->getOrCreateInteraction();

        $interaction->setRating($value);

        $this->entityManager->persist($interaction);

        $this->book->setUpdated(new \DateTimeImmutable('now'));
        $this->entityManager->persist($this->book);
        $this->entityManager->flush();
        $this->interaction = $interaction;

        $this->refreshList();
    }

    /**
     * After a change: the dialog form starts from the new values (the form is submitted again when the component
     * renders, which would put the former values back), and in lists, where the book card or row next to the menu
     * shows the reading state too, the page reloads. The book page panel shows everything it changes.
     */
    private function refreshList(): void
    {
        $this->resetForm();
        if ($this->layout !== 'panel') {
            $this->dispatchBrowserEvent('manager:flush');
        }
    }
}
