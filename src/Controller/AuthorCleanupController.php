<?php

namespace App\Controller;

use App\Entity\AuthorAlias;
use App\Entity\AuthorDuplicateDismissal;
use App\Metadata\Authors\AuthorAliases;
use App\Metadata\Authors\AuthorDuplicateFinder;
use App\Metadata\BookListMerger;
use App\Repository\AuthorAliasRepository;
use App\Repository\BookRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Librarians find the authors written in several ways (or not authors at all) and merge them.
 */
#[Route('/librarian/authors')]
#[IsGranted('ROLE_ADMIN')]
class AuthorCleanupController extends AbstractController
{
    public function __construct(
        private readonly BookRepository $bookRepository,
        private readonly AuthorDuplicateFinder $finder,
        private readonly AuthorAliasRepository $aliasRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly BookListMerger $merger,
        private readonly TranslatorInterface $translator,
        private readonly AuthorAliases $aliases,
    ) {
    }

    #[Route('', name: 'app_author_cleanup', methods: ['GET'])]
    public function index(): Response
    {
        $authors = [];
        foreach ($this->bookRepository->getAllAuthors() as $group) {
            if ($group['item'] !== null) {
                $authors[$group['item']] = $group['bookCount'];
            }
        }

        return $this->render('author/cleanup.html.twig', [
            'found' => $this->finder->find($authors),
            'aliases' => $this->aliasRepository->findBy([], ['canonical' => 'ASC', 'alias' => 'ASC']),
            'authorCount' => count($authors),
        ]);
    }

    #[Route('/merge', name: 'app_author_cleanup_merge', methods: ['POST'])]
    public function merge(Request $request): Response
    {
        $this->checkToken($request, 'author_cleanup');
        $names = $this->names($request);
        $custom = trim($request->getPayload()->getString('into_custom'));
        $into = $custom !== '' ? $custom : $request->getPayload()->getString('into');
        $into = trim((string) preg_replace('/\s+/u', ' ', $into));
        if ($into === '' || mb_strlen($into) > 100 || $names === []) {
            $this->addFlash('danger', 'author-cleanup.invalid');

            return $this->redirectToRoute('app_author_cleanup');
        }

        $books = $this->merger->mergeAuthors($names, $into);
        $this->addFlash('success', $this->translator->trans('author-cleanup.merged', ['into' => $into, 'count' => count($books)]));

        return $this->redirectToRoute('app_author_cleanup');
    }

    #[Route('/dismiss', name: 'app_author_cleanup_dismiss', methods: ['POST'])]
    public function dismiss(Request $request): Response
    {
        $this->checkToken($request, 'author_cleanup');
        $names = $this->names($request);
        if (count($names) > 1 && $this->entityManager->getRepository(AuthorDuplicateDismissal::class)->findOneBy(['namesKey' => AuthorDuplicateDismissal::key($names)]) === null) {
            $this->entityManager->persist(new AuthorDuplicateDismissal($names));
            $this->entityManager->flush();
        }

        return $this->redirectToRoute('app_author_cleanup');
    }

    #[Route('/alias/{id}/delete', name: 'app_author_cleanup_alias_delete', methods: ['POST'])]
    public function deleteAlias(Request $request, AuthorAlias $alias): Response
    {
        $this->checkToken($request, 'author_alias'.$alias->getId());
        $this->aliases->forget($alias);
        $this->entityManager->flush();

        return $this->redirectToRoute('app_author_cleanup', ['_fragment' => 'aliases']);
    }

    private function checkToken(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }
    }

    /**
     * @return list<string>
     */
    private function names(Request $request): array
    {
        $names = $request->getPayload()->all('names');

        return array_values(array_unique(array_filter(array_map(static fn (mixed $n): string => is_string($n) ? trim($n) : '', $names), static fn (string $n): bool => $n !== '')));
    }
}
