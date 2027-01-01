<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\MissingBook;
use App\Metadata\MissingBookList;
use App\Metadata\Series\IndexerLinks;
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
    public function __construct(private readonly EntityManagerInterface $entityManager, private readonly TranslatorInterface $translator)
    {
    }

    #[Route('', name: 'app_missing_books', methods: ['GET'])]
    public function index(Request $request, MissingBookList $missingBooks, IndexerLinks $indexerLinks): Response
    {
        $query = $this->listQuery($request);
        $list = $missingBooks->find($query['tab'] ?? null, $query['sort'] ?? '', $query['q'] ?? '', $request->query->getInt('page', 1));
        $services = $indexerLinks->services();
        $links = [];
        foreach ([...$list['series'], ...$list['sections']] as $group) {
            foreach ($group['books'] as $missing) {
                $links[(int) $missing->getId()] = IndexerLinks::forBook($missing, $services);
            }
        }

        return $this->render('serie/missing.html.twig', [
            ...$list,
            'links' => $links,
            'hasIndexers' => $services !== [],
            'search' => $query['q'] ?? '',
            // Kept by the links and the forms of the page
            'query' => [...$query, 'tab' => $list['tab']],
        ]);
    }

    #[Route('/{id}/remove', name: 'app_missing_books_remove', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function remove(Request $request, MissingBook $missing): Response
    {
        $this->checkToken($request);
        $this->entityManager->remove($missing);
        $this->entityManager->flush();
        $this->addFlash('success', $this->translator->trans('missing-books.removed', ['title' => $missing->getTitle()]));

        return $this->back($request);
    }

    #[Route('/remove', name: 'app_missing_books_remove_selected', methods: ['POST'])]
    public function removeSelected(Request $request, MissingBookRepository $missingBooks): Response
    {
        $this->checkToken($request);
        $selected = $missingBooks->findBy(['id' => array_map(intval(...), array_filter($request->getPayload()->all('ids'), is_numeric(...)))]);
        foreach ($selected as $missing) {
            $this->entityManager->remove($missing);
        }
        $this->entityManager->flush();
        $this->addFlash('success', $this->translator->trans('missing-books.removed-selected', ['count' => count($selected)]));

        return $this->back($request);
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid('missing_books', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }
    }

    private function back(Request $request): Response
    {
        $page = $request->query->getInt('page');

        return $this->redirectToRoute('app_missing_books', [...$this->listQuery($request), ...($page > 1 ? ['page' => $page] : [])]);
    }

    /**
     * @return array<string, string>
     */
    private function listQuery(Request $request): array
    {
        $query = [];
        foreach (['tab', 'sort', 'q'] as $name) {
            $query[$name] = trim($request->query->getString($name));
        }

        return array_filter($query, static fn (string $value): bool => $value !== '');
    }
}
