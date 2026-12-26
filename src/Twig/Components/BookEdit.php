<?php

namespace App\Twig\Components;

use App\Entity\Book;
use App\Form\BookType;
use App\Security\Voter\BookVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Book edition form, in a modal.
 */
#[AsLiveComponent]
final class BookEdit extends AbstractController
{
    use DefaultActionTrait;
    use ComponentWithFormTrait;

    #[LiveProp(fieldName: 'formData', updateFromParent: true)]
    public Book $book;

    public function __construct(
        private readonly RouterInterface $router,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    protected function instantiateForm(): FormInterface
    {
        return $this->createForm(BookType::class, $this->book);
    }

    #[LiveAction]
    public function save(Request $request): RedirectResponse
    {
        $this->denyAccessUnlessGranted(BookVoter::EDIT, $this->book);

        // Submit the form! If validation fails, an exception is thrown
        // and the component is automatically re-rendered with the errors
        $this->submitForm();

        /** @var Book $book */
        $book = $this->getForm()->getData();
        $this->entityManager->persist($book);
        $this->entityManager->flush();

        $this->addFlash('success', 'Book saved!');

        return $this->redirect($request->headers->get('referer') ?? $this->router->generate('app_book', [
            'book' => $book->getId(),
            'slug' => $book->getSlug(),
        ]));
    }
}
