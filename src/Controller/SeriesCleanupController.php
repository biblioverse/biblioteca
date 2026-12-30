<?php

namespace App\Controller;

use App\Entity\Book;
use App\Metadata\BookListMerger;
use App\Metadata\FileMetadataComparison;
use App\Metadata\Series\SeriesHealth;
use App\Repository\BookRepository;
use App\Repository\MissingBookRepository;
use App\Service\Search\BookBulkIndexer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Librarians fix series: the volumes of one series (numbers and titles), and the series with issues in the library.
 */
#[Route('/librarian/series')]
#[IsGranted('ROLE_ADMIN')]
class SeriesCleanupController extends AbstractController
{
    public function __construct(
        private readonly BookRepository $bookRepository,
        private readonly SeriesHealth $seriesHealth,
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator,
        private readonly BookListMerger $merger,
        private readonly BookBulkIndexer $bulkIndexer,
        private readonly FileMetadataComparison $comparison,
        private readonly MissingBookRepository $missingBooks,
    ) {
    }

    #[Route('', name: 'app_series_cleanup', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('serie/cleanup.html.twig', $this->seriesHealth->library());
    }

    #[Route('/merge', name: 'app_series_cleanup_merge', methods: ['POST'])]
    public function merge(Request $request): Response
    {
        $this->checkToken($request, 'series_cleanup');
        $names = array_values(array_filter(array_map(static fn (mixed $n): string => is_string($n) ? trim($n) : '', $request->getPayload()->all('names')), static fn (string $n): bool => $n !== ''));
        $into = trim($request->getPayload()->getString('into'));
        if ($names !== [] && $into !== '') {
            $books = $this->merger->mergeSeries($names, $into);
            $this->addFlash('success', $this->translator->trans('series-cleanup.merged', ['into' => $into, 'count' => count($books)]));
        }

        return $this->redirectToRoute('app_series_cleanup');
    }

    /**
     * The volumes of a series, to number and title; ?from=files proposes the values written in the files.
     */
    #[Route('/edit', name: 'app_series_editor', methods: ['GET'])]
    public function edit(Request $request): Response
    {
        $name = $request->query->getString('name');
        $books = $this->books($name);

        $rows = [];
        foreach ($books as $book) {
            $row = ['book' => $book, 'index' => $book->getSerieIndex(), 'title' => $book->getTitle(), 'fromFile' => []];
            if ($request->query->getString('from') === 'files') {
                try {
                    $file = $this->comparison->fileValues($book);
                    if ($file['title'] !== null && $file['title'] !== $book->getTitle()) {
                        $row['title'] = $file['title'];
                        $row['fromFile'][] = 'title';
                    }
                    if ($file['serieIndex'] !== null && $file['serieIndex'] !== $book->getSerieIndex()) {
                        $row['index'] = $file['serieIndex'];
                        $row['fromFile'][] = 'index';
                    }
                } catch (\Throwable) {
                    $row['fromFile'][] = 'unreadable';
                }
            }
            $rows[] = $row;
        }

        return $this->render('serie/editor.html.twig', [
            'serie' => $name,
            'rows' => $rows,
            'health' => $this->seriesHealth->forBooks($books, $this->missingBooks->openNumbers($name)),
            'fromFiles' => $request->query->getString('from') === 'files',
        ]);
    }

    #[Route('/edit', name: 'app_series_editor_save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        $this->checkToken($request, 'series_editor');
        $name = $request->getPayload()->getString('name');
        $values = $request->getPayload()->all('books');
        // The volumes are indexed by batches, not one request each
        $changed = $this->bulkIndexer->deferred(function () use ($name, $values): int {
            $changed = 0;
            foreach ($this->books($name) as $book) {
                $value = $values[(string) $book->getId()] ?? null;
                if (!is_array($value)) {
                    continue;
                }
                $title = is_string($value['title'] ?? null) ? trim($value['title']) : '';
                $index = is_string($value['index'] ?? null) ? trim(str_replace(',', '.', $value['index'])) : '';
                $before = [$book->getTitle(), $book->getSerieIndex()];
                if ($title !== '') {
                    $book->setTitle($title);
                }
                $book->setSerieIndex(is_numeric($index) ? (float) $index : null);
                if ($before !== [$book->getTitle(), $book->getSerieIndex()]) {
                    ++$changed;
                }
            }
            $this->entityManager->flush();

            return $changed;
        });
        $this->addFlash('success', $this->translator->trans('series-editor.saved', ['count' => $changed]));

        return $this->redirectToRoute('app_serie_detail', ['name' => $name]);
    }

    /**
     * @return list<Book>
     */
    private function books(string $name): array
    {
        $books = $name === '' ? [] : $this->bookRepository->findBy(['serie' => $name], ['serieIndex' => 'ASC', 'title' => 'ASC']);
        if ($books === []) {
            throw $this->createNotFoundException('No books in this series');
        }
        // Numbered volumes first: pasted titles follow the order of the volumes
        usort($books, static fn (Book $a, Book $b): int => [($a->getSerieIndex() ?? 0.0) <= 0.0, $a->getSerieIndex(), $a->getTitle()] <=> [($b->getSerieIndex() ?? 0.0) <= 0.0, $b->getSerieIndex(), $b->getTitle()]);

        return $books;
    }

    private function checkToken(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }
    }
}
