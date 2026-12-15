<?php

namespace App\Controller;

use App\Entity\Book;
use App\Entity\ThemaTagMapping;
use App\Metadata\Thema\ThemaImporter;
use App\Metadata\Thema\ThemaScheme;
use App\Metadata\Thema\ThemaTagMappings;
use App\Repository\BookRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Librarians classify the library with Thema: import the codes, map tags to codes and apply them to their books.
 */
#[Route('/librarian/thema')]
#[IsGranted('ROLE_ADMIN')]
class ThemaController extends AbstractController
{
    public const int PER_PAGE = 50;

    public function __construct(
        private readonly ThemaScheme $scheme,
        private readonly ThemaTagMappings $mappings,
        private readonly TranslatorInterface $translator,
        private readonly BookRepository $bookRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ThemaImporter $importer,
    ) {
    }

    #[Route('', name: 'app_thema', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $search = mb_strtolower(trim($request->query->getString('q')));
        /** @var array<int|string, int> $tags numeric tags become integer keys */
        $tags = [];
        foreach ($this->bookRepository->getAllTags() as $group) {
            if ($group['item'] !== null && ($search === '' || str_contains(mb_strtolower($group['item']), $search))) {
                $tags[$group['item']] = $group['bookCount'];
            }
        }
        arsort($tags);
        $page = max(1, $request->query->getInt('page', 1));
        $locale = $this->translator->getLocale();

        $pageTags = array_map(strval(...), array_keys(array_slice($tags, ($page - 1) * self::PER_PAGE, self::PER_PAGE, true)));
        $mappings = array_values(array_filter(array_map($this->mappings->get(...), $pageTags)));
        $pending = $this->mappings->pendingCounts($mappings);

        $rows = [];
        foreach ($pageTags as $tag) {
            $mapping = $this->mappings->get($tag);
            $codes = $mapping?->getCodes() ?? [];
            $rows[] = [
                'tag' => $tag,
                'anchor' => md5($tag),
                'books' => $tags[$tag],
                'codes' => array_map(fn (string $code): array => ['value' => $code, 'text' => ThemaAutocompleteController::text($this->scheme, $code, $locale)], $codes),
                'removeTag' => $mapping?->isRemoveTag() ?? false,
                'pending' => $mapping instanceof ThemaTagMapping ? $pending[$mapping->getTagKey()] ?? 0 : 0,
                'suggestions' => $mapping instanceof ThemaTagMapping ? [] : array_map(fn (string $code): array => ['value' => $code, 'text' => ThemaAutocompleteController::text($this->scheme, $code, $locale), 'label' => $this->scheme->label($code, $locale)], $this->scheme->search($tag, $locale, 3)),
            ];
        }

        return $this->render('thema/index.html.twig', [
            'imported' => $this->scheme->isImported(),
            'rows' => $rows,
            'tagCount' => count($tags),
            'page' => $page,
            'perPage' => self::PER_PAGE,
            'search' => $request->query->getString('q'),
            'books' => (int) $this->entityManager->createQueryBuilder()->select('count(b.id)')->from(Book::class, 'b')->getQuery()->getSingleScalarResult(),
            'classified' => (int) $this->entityManager->createQueryBuilder()->select('count(b.id)')->from(Book::class, 'b')->where('b.thema IS NOT NULL')->getQuery()->getSingleScalarResult(),
            'version' => ThemaImporter::VERSION,
        ]);
    }

    #[Route('/import', name: 'app_thema_import', methods: ['POST'])]
    public function import(Request $request): Response
    {
        $this->checkToken($request);
        set_time_limit(300);
        try {
            $result = $this->importer->import();
            $this->addFlash('success', $this->translator->trans('thema.imported', ['count' => $result['total']]));
        } catch (\Throwable $e) {
            $this->addFlash('danger', $this->translator->trans('thema.import-failed').' '.$e->getMessage());
        }

        return $this->redirectToRoute('app_thema');
    }

    #[Route('/mapping', name: 'app_thema_mapping', methods: ['POST'])]
    public function mapping(Request $request): Response
    {
        $this->checkToken($request);
        $tag = trim($request->getPayload()->getString('tag'));
        $codes = array_values(array_filter(array_map(static fn (string $c): string => strtoupper(trim($c)), explode(',', $request->getPayload()->getString('codes'))), $this->scheme->has(...)));
        if ($tag !== '') {
            $this->mappings->save($tag, $codes, $request->getPayload()->getBoolean('removeTag'));
        }

        $parameters = array_filter(['q' => $request->getPayload()->getString('q'), 'page' => $request->getPayload()->getInt('page', 1)], static fn (string|int $value): bool => $value !== '' && $value !== 1);

        return $this->redirect($this->generateUrl('app_thema', $parameters).'#tag-'.md5($tag));
    }

    /**
     * Applies a tag's codes to its next books: the page calls it again until none is left.
     */
    #[Route('/apply', name: 'app_thema_apply', methods: ['POST'])]
    public function apply(Request $request): JsonResponse
    {
        $this->checkToken($request);

        return new JsonResponse($this->mappings->applyNext($request->getPayload()->getString('tag')));
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid('thema', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }
    }
}
