<?php

declare(strict_types=1);

namespace App\Twig\Extension;

use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\User;
use App\Service\BookInteractionLookup;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Attribute\AsTwigFunction;

/**
 * book_interaction(book): the current user's interaction with a book, for lists of books (see BookInteractionLookup).
 */
final readonly class BookInteractionExtension
{
    public function __construct(private BookInteractionLookup $lookup, private Security $security)
    {
    }

    #[AsTwigFunction('book_interaction')]
    public function bookInteraction(Book $book): ?BookInteraction
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $this->lookup->forBook($book, $user) : null;
    }
}
