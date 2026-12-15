<?php

namespace App\Twig\Components;

use App\Entity\Book;
use App\Security\Voter\BookVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\ValidatableComponentTrait;

#[AsLiveComponent(method: 'get')]
class InlineEditVerified extends AbstractController
{
    use DefaultActionTrait;
    use ValidatableComponentTrait;
    use ComponentToolsTrait;

    #[LiveProp]
    public Book $book;

    public ?string $flashMessage = null;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    #[LiveAction]
    public function toggle(): void
    {
        $this->denyAccessUnlessGranted(BookVoter::EDIT, $this->book);
        $this->book->setVerified(!$this->book->isVerified());
        $this->entityManager->flush();
        $this->dispatchBrowserEvent('manager:flush');
        $this->flashMessage = ' book updated';
    }
}
