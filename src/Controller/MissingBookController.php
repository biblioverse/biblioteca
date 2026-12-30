<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\MissingBook;
use App\Metadata\Series\IndexerLinks;
use App\Metadata\StandaloneMissingBooks;
use App\Repository\BookRepository;
use App\Repository\MissingBookRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The books to find (volumes completing the series, standalone books), recorded by the MCP clients (add_missing_books).
 */
#[Route('/librarian/missing-books')]
#[IsGranted('ROLE_ADMIN')]
class MissingBookController extends AbstractController
{
    #[Route('', name: 'app_missing_books', methods: ['GET'])]
    public function index(MissingBookRepository $missingBooks, StandaloneMissingBooks $standaloneBooks, BookRepository $bookRepository, IndexerLinks $indexerLinks): Response
    {
        $services = $indexerLinks->services();
        $series = [];
        $volumes = $missingBooks->findOpen();
        foreach ($volumes as $missing) {
            $series[(string) $missing->getSerie()][] = $missing;
        }
        $standalone = $standaloneBooks->findOpen();
        $links = [];
        foreach ([...$standalone, ...$volumes] as $missing) {
            $links[(int) $missing->getId()] = IndexerLinks::forBook($missing, $services);
        }

        return $this->render('serie/missing.html.twig', [
            'series' => $series,
            'standalone' => $standalone,
            'count' => count($links),
            'links' => $links,
            'hasIndexers' => $services !== [],
            // A series renamed book by book has no page any more
            'known' => $series === [] ? [] : $bookRepository->findExistingSeries(array_map(strval(...), array_keys($series))),
        ]);
    }

    #[Route('/{id}/remove', name: 'app_missing_books_remove', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function remove(Request $request, MissingBook $missing, EntityManagerInterface $entityManager, TranslatorInterface $translator): Response
    {
        if (!$this->isCsrfTokenValid('missing_books', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }
        $entityManager->remove($missing);
        $entityManager->flush();
        $this->addFlash('success', $translator->trans('missing-books.removed', ['title' => $missing->getTitle()]));

        return $this->redirectToRoute('app_missing_books');
    }
}
