<?php

namespace App\Controller;

use App\Entity\Book;
use App\Metadata\Thema\ThemaImporter;
use App\Metadata\Thema\ThemaScheme;
use App\Metadata\Thema\ThemaSuggestions;
use App\Repository\BookRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Librarians classify the books with Thema: import the codes, then give codes to the books, helped by those of their series and authors.
 */
#[Route('/librarian/thema')]
#[IsGranted('ROLE_ADMIN')]
class ThemaController extends AbstractController
{
    public const int PER_PAGE = 25;

    public function __construct(
        private readonly ThemaScheme $scheme,
        private readonly ThemaSuggestions $suggestions,
        private readonly TranslatorInterface $translator,
        private readonly BookRepository $bookRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ThemaImporter $importer,
    ) {
    }

    #[Route('', name: 'app_thema', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $search = trim($request->query->getString('q'));
        $all = $request->query->getBoolean('all');
        $page = max(1, $request->query->getInt('page', 1));
        $locale = $this->translator->getLocale();

        $qb = $this->entityManager->createQueryBuilder()->from(Book::class, 'b');
        if (!$all) {
            $qb->andWhere('b.thema IS NULL');
        }
        if ($search !== '') {
            $qb->andWhere('b.title LIKE :q OR b.serie LIKE :q OR b.authors LIKE :q')->setParameter('q', '%'.addcslashes($search, '%_\\').'%');
        }
        $total = (int) (clone $qb)->select('count(b.id)')->getQuery()->getSingleScalarResult();
        /** @var list<Book> $books */
        $books = $qb->select('b')
            // Series together, in order, so a series can be classified at once
            ->orderBy('b.serie')->addOrderBy('b.serieIndex')->addOrderBy('b.title')->addOrderBy('b.id')
            ->setFirstResult(($page - 1) * self::PER_PAGE)->setMaxResults(self::PER_PAGE)
            ->getQuery()->getResult();

        $suggestions = $this->suggestions->forBooks($books);
        $text = fn (string $code): string => ThemaAutocompleteController::text($this->scheme, $code, $locale);
        $rows = [];
        foreach ($books as $book) {
            $rows[] = [
                'book' => $book,
                'codes' => array_map(static fn (string $code): array => ['value' => $code, 'text' => $text($code)], $book->getThema()),
                'suggestions' => array_map(fn (array $suggestion): array => [
                    'value' => $suggestion['code'],
                    'text' => $text($suggestion['code']),
                    'label' => $this->scheme->label($suggestion['code'], $locale),
                    'source' => $suggestion['source'],
                    'books' => $suggestion['books'],
                ], array_values(array_filter($suggestions[(int) $book->getId()] ?? [], fn (array $suggestion): bool => $this->scheme->has($suggestion['code'])))),
                'serieUnclassified' => $book->getSerie() !== null && $book->getSerie() !== '' ? $this->unclassifiedInSerie($book->getSerie(), (int) $book->getId()) : 0,
            ];
        }

        return $this->render('thema/index.html.twig', [
            'imported' => $this->scheme->isImported(),
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'perPage' => self::PER_PAGE,
            'search' => $search,
            'all' => $all,
            'books' => $this->bookRepository->count(),
            'unclassified' => $this->bookRepository->count(['thema' => null]),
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

    /**
     * Saves a book's codes, and optionally gives them to the unclassified books of its series.
     */
    #[Route('/books/{id}', name: 'app_thema_book', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function classify(Request $request, Book $book): Response
    {
        $this->checkToken($request);
        $payload = $request->getPayload();
        $codes = array_values(array_filter(array_map(static fn (string $c): string => strtoupper(trim($c)), explode(',', $payload->getString('codes'))), $this->scheme->has(...)));
        // Subjects first, as the main subject is the first code
        $subjects = array_values(array_filter($codes, static fn (string $code): bool => !ctype_digit($code[0])));
        $codes = [...$subjects, ...array_diff($codes, $subjects)];
        $book->setThema($codes);

        $count = 1;
        if ($codes !== [] && $payload->getBoolean('serie') && $book->getSerie() !== null && $book->getSerie() !== '') {
            foreach ($this->bookRepository->findBy(['serie' => $book->getSerie(), 'thema' => null]) as $other) {
                $other->setThema($codes);
                ++$count;
            }
        }
        $this->entityManager->flush();
        $this->addFlash('success', $this->translator->trans('thema.saved', ['count' => $count]));

        $all = $payload->getBoolean('all');
        $parameters = array_filter(['q' => $payload->getString('q'), 'all' => $all ? 1 : 0, 'page' => $payload->getInt('page', 1)], static fn (string|int $value, string $key): bool => $key === 'page' ? $value !== 1 : $value !== '' && $value !== 0, ARRAY_FILTER_USE_BOTH);

        // Unclassified books leave the list once saved: only the full list keeps the book's place
        return $this->redirect($this->generateUrl('app_thema', $parameters).($all ? '#book-'.$book->getId() : ''));
    }

    private function unclassifiedInSerie(string $serie, int $exceptId): int
    {
        return (int) $this->entityManager->createQueryBuilder()->select('count(b.id)')->from(Book::class, 'b')
            ->where('b.serie = :serie')->andWhere('b.thema IS NULL')->andWhere('b.id != :id')
            ->setParameter('serie', $serie)->setParameter('id', $exceptId)
            ->getQuery()->getSingleScalarResult();
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid('thema', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }
    }
}
