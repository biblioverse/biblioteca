<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Shelf;
use App\Entity\User;
use App\Service\ShelfManager;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class ShelfController extends AbstractController
{
    public function __construct(private readonly ShelfManager $shelfManager)
    {
    }

    #[Route('/shelf/{slug:shelf}', name: 'app_shelf')]
    public function index(Shelf $shelf): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || $shelf->getUser()->getId() !== $user->getId()) {
            throw $this->createAccessDeniedException('This shelf belongs to another user');
        }

        $books = $this->shelfManager->getBooksInShelf($shelf);

        return $this->render('shelf/index.html.twig', [
            'shelf' => $shelf,
            'books' => $books,
        ]);
    }
}
