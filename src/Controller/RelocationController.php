<?php

namespace App\Controller;

use App\Service\BookFiles\Relocation;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Librarians see the books whose file is not where the naming format puts it, and move them.
 */
#[Route('/librarian/relocation')]
#[IsGranted('ROLE_ADMIN')]
class RelocationController extends AbstractController
{
    public const int PER_PAGE = 100;
    public const int BATCH = 50;

    public function __construct(
        private readonly Relocation $relocation,
        private readonly TranslatorInterface $translator,
        #[Autowire(param: 'ALLOW_BOOK_RELOCATION')]
        private readonly bool $allowBookRelocation,
    ) {
    }

    #[Route('', name: 'app_relocation', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $scan = $this->relocation->scan($request->query->getBoolean('rescan'));
        if ($request->query->getBoolean('rescan')) {
            return $this->redirectToRoute('app_relocation');
        }
        $page = max(1, $request->query->getInt('page', 1));
        $missingPage = max(1, $request->query->getInt('missing', 1));

        return $this->render('relocation/index.html.twig', [
            'scan' => $scan,
            'misplaced' => array_slice($scan['misplaced'], ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            'missing' => array_slice($scan['missing'], ($missingPage - 1) * self::PER_PAGE, self::PER_PAGE),
            'page' => $page,
            'missingPage' => $missingPage,
            'perPage' => self::PER_PAGE,
            'allowed' => $this->allowBookRelocation,
        ]);
    }

    /**
     * Moves the chosen books (a row's button, or the selected rows).
     */
    #[Route('/move', name: 'app_relocation_move', methods: ['POST'])]
    public function move(Request $request): Response
    {
        $this->check($request);
        $ids = array_values(array_map(intval(...), array_filter($request->getPayload()->all('ids'), is_numeric(...))));
        $result = $this->relocation->relocate($ids);
        if ($result['moved'] > 0) {
            $this->addFlash('success', $this->translator->trans('relocation.moved', ['count' => $result['moved']]));
        }
        foreach ($result['failed'] as $failure) {
            $this->addFlash('danger', $failure['title'].': '.$failure['error']);
        }

        return $this->redirectToRoute('app_relocation', ['page' => $request->getPayload()->getInt('page', 1)]);
    }

    /**
     * Moves the next books of the list: the page calls it again until none is left.
     */
    #[Route('/batch', name: 'app_relocation_batch', methods: ['POST'])]
    public function batch(Request $request): JsonResponse
    {
        $this->check($request);
        $scan = $this->relocation->scan();
        // Books that failed are skipped by the next calls
        $skip = array_map(intval(...), array_filter($request->getPayload()->all('skip'), is_numeric(...)));
        $ids = array_slice(array_values(array_diff(array_column($scan['misplaced'], 'id'), $skip)), 0, self::BATCH);
        $result = $this->relocation->relocate($ids);
        $remaining = count(array_diff(array_column($this->relocation->scan()['misplaced'], 'id'), $skip, array_column($result['failed'], 'id')));
        if ($remaining === 0) {
            $this->relocation->removeEmptyFolders();
        }

        return new JsonResponse($result + ['remaining' => $remaining]);
    }

    private function check(Request $request): void
    {
        if (!$this->allowBookRelocation) {
            throw $this->createAccessDeniedException('Book relocation is not allowed (ALLOW_BOOK_RELOCATION)');
        }
        if (!$this->isCsrfTokenValid('relocation', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }
    }
}
