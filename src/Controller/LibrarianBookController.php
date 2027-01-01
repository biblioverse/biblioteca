<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Book;
use App\Entity\Library;
use App\Entity\User;
use App\Library\Libraries;
use App\Metadata\BookWorklist;
use App\Security\Voter\BookVoter;
use App\Security\Voter\RelocationVoter;
use App\Service\BookFiles\Relocation;
use App\Service\BookFileSystemManagerInterface;
use App\Service\Search\BookBulkIndexer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The books to work on: what is to verify or to complete, and the changes on many books at once. The page sends the
 * chosen books by batches (assets/controllers/worklist_controller.js), so that thousands of books can be changed.
 */
#[IsGranted('ROLE_ADMIN')]
class LibrarianBookController extends AbstractController
{
    public const int PER_PAGE = 50;
    /** Books accepted in one call */
    public const int BATCH = 100;
    /** The same for the actions on the files, slower */
    public const int FILE_BATCH = 20;

    private const string SORT_COOKIE = 'librarian_books_sort';
    private const array EDITS = ['add_tags', 'remove_tags', 'set_tags', 'set_authors', 'set_serie', 'set_publisher'];

    public function __construct(
        private readonly BookWorklist $worklist,
        private readonly EntityManagerInterface $entityManager,
        private readonly BookBulkIndexer $bulkIndexer,
        private readonly BookFileSystemManagerInterface $fileSystemManager,
        private readonly Relocation $relocation,
        private readonly Libraries $libraries,
        private readonly TranslatorInterface $translator,
        #[Autowire(param: 'ALLOW_BOOK_RELOCATION')]
        private readonly bool $allowBookRelocation,
    ) {
    }

    #[Route('/librarian/books', name: 'app_librarian_books', methods: ['GET'])]
    public function index(Request $request): Response
    {
        [$view, $sort, $filters] = $this->criteria($request);
        $found = $this->worklist->find($view, $sort, $filters, $this->user());
        $total = count($found['ids']);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = max(1, min($pages, $request->query->getInt('page', 1)));

        // Consecutive books of the same folder, series or author
        $sections = [];
        $previous = null;
        foreach ($this->worklist->books(array_slice($found['ids'], ($page - 1) * self::PER_PAGE, self::PER_PAGE), $this->user()) as $book) {
            $key = BookWorklist::groupKey($sort, $book->getBookPath(), $book->getSerie(), $book->getAuthors());
            if ($sections === [] || $key !== $previous) {
                $authors = $book->getAuthors();
                $sections[] = [
                    'name' => match (BookWorklist::SORTS[$sort]) {
                        'folder' => $book->getBookPath(),
                        'serie' => (string) $book->getSerie(),
                        'author' => (string) reset($authors),
                        default => null,
                    },
                    'total' => $key === null ? $total : $found['groups'][$key] ?? 0,
                    'books' => [],
                ];
                $previous = $key;
            }
            $sections[array_key_last($sections)]['books'][] = $book;
        }

        $libraries = $this->libraries->visibleTo($this->user());
        $response = $this->render('librarian/books.html.twig', [
            'view' => $view,
            'sort' => $sort,
            'groupedBy' => BookWorklist::SORTS[$sort],
            'filters' => $filters,
            // Kept by the links of the page
            'query' => array_filter([...$filters, 'library' => (string) $filters['library']?->getId(), 'view' => $view, 'sort' => $sort], static fn (string $value): bool => $value !== ''),
            'counts' => $found['counts'],
            'total' => $total,
            'sections' => $sections,
            'page' => $page,
            'pages' => $pages,
            'libraries' => count($libraries) > 1 ? $libraries : [],
            'canRelocate' => $this->allowBookRelocation,
        ]);
        if ($request->query->has('sort')) {
            $response->headers->setCookie(new Cookie(self::SORT_COOKIE, $sort, '+1 year'));
        }

        return $response;
    }

    #[Route('/not-verified', name: 'app_notverified', methods: ['GET'])]
    public function formerPage(): Response
    {
        return $this->redirectToRoute('app_librarian_books', [], Response::HTTP_MOVED_PERMANENTLY);
    }

    /**
     * Every book of a view, for the actions on more than the page.
     */
    #[Route('/librarian/books/ids', name: 'app_librarian_books_ids', methods: ['GET'])]
    public function ids(Request $request): JsonResponse
    {
        [$view, $sort, $filters] = $this->criteria($request);

        return new JsonResponse(['ids' => $this->worklist->find($view, $sort, $filters, $this->user())['ids']]);
    }

    /**
     * The edition dialog of a book, loaded when it is opened: fifty forms would slow the page down.
     */
    #[Route('/librarian/books/{id}/edit', name: 'app_librarian_books_edit', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function edit(Book $book): Response
    {
        $this->denyAccessUnlessGranted(BookVoter::VIEW, $book);

        return $this->render('librarian/_book_edit.html.twig', ['book' => $book]);
    }

    /**
     * One batch of an action. The last one announces the whole on the next page, unless the page stays to show failures.
     */
    #[Route('/librarian/books/apply', name: 'app_librarian_books_apply', methods: ['POST'])]
    public function apply(Request $request): JsonResponse
    {
        $payload = $request->getPayload();
        if (!$this->isCsrfTokenValid('librarian_books', $payload->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }
        $action = $payload->getString('action');
        $values = array_values(array_filter(array_map(static fn (mixed $value): string => is_string($value) ? trim($value) : '', $payload->all('values')), static fn (string $value): bool => $value !== ''));
        $ids = array_values(array_unique(array_map(intval(...), array_filter($payload->all('ids'), is_numeric(...)))));
        if (count($ids) > self::BATCH) {
            return new JsonResponse(['error' => sprintf('At most %d books at a time', self::BATCH)], Response::HTTP_BAD_REQUEST);
        }
        if (in_array($action, self::EDITS, true) && $values === []) {
            return new JsonResponse(['error' => $this->translator->trans('librarian-books.no-value')], Response::HTTP_BAD_REQUEST);
        }

        $books = $this->worklist->books($ids, $this->user());
        foreach ($books as $book) {
            $this->denyAccessUnlessGranted(BookVoter::EDIT, $book);
        }
        $failed = match (true) {
            in_array($action, ['verify', 'unverify', ...self::EDITS], true) => $this->change($books, $action, $values),
            $action === 'covers' => $this->extractCovers($books),
            $action === 'relocate' => $this->relocate($books),
            default => null,
        };
        if ($failed === null) {
            return new JsonResponse(['error' => 'Unknown action'], Response::HTTP_BAD_REQUEST);
        }
        $done = count($books) - count($failed);
        if ($payload->getBoolean('last') && $failed === []) {
            $this->addFlash('success', $this->translator->trans('librarian-books.done', ['count' => $done + max(0, $payload->getInt('before'))]));
        }

        return new JsonResponse(['done' => $done, 'failed' => $failed]);
    }

    /**
     * @param list<Book> $books
     * @param list<string> $values
     *
     * @return list<array{id: int, title: string, error: string}>
     */
    private function change(array $books, string $action, array $values): array
    {
        // The books are indexed by batches, not one request each
        $this->bulkIndexer->deferred(function () use ($books, $action, $values): void {
            foreach ($books as $book) {
                match ($action) {
                    'verify' => $book->setVerified(true),
                    'unverify' => $book->setVerified(false),
                    'add_tags' => array_map($book->addTag(...), $values),
                    'remove_tags' => array_map($book->removeTag(...), $values),
                    'set_tags' => $book->setTags($values),
                    'set_authors' => $book->setAuthors($values),
                    'set_serie' => $book->setSerie($values[0] ?? null),
                    'set_publisher' => $book->setPublisher($values[0] ?? null),
                    default => throw new \LogicException('Unknown action '.$action),
                };
            }
            $this->entityManager->flush();
        });

        return [];
    }

    /**
     * @param list<Book> $books
     *
     * @return list<array{id: int, title: string, error: string}>
     */
    private function extractCovers(array $books): array
    {
        set_time_limit(0);
        $failed = [];
        foreach ($books as $book) {
            try {
                $this->fileSystemManager->extractCover($book);
            } catch (\Throwable $e) {
                $failed[] = ['id' => (int) $book->getId(), 'title' => $book->getDisplayTitle(), 'error' => $e->getMessage()];
            }
        }
        $this->entityManager->flush();

        return $failed;
    }

    /**
     * @param list<Book> $books
     *
     * @return list<array{id: int, title: string, error: string}>
     */
    private function relocate(array $books): array
    {
        set_time_limit(0);
        $failed = [];
        $ids = [];
        foreach ($books as $book) {
            if (!$this->isGranted(RelocationVoter::RELOCATE, $book)) {
                $failed[] = ['id' => (int) $book->getId(), 'title' => $book->getDisplayTitle(), 'error' => $this->translator->trans('librarian-books.not-relocatable')];
            } elseif ($this->fileSystemManager->needsRelocation($book)) {
                $ids[] = (int) $book->getId();
            }
        }

        return [...$failed, ...($ids === [] ? [] : $this->relocation->relocate($ids)['failed'])];
    }

    /**
     * @return array{string, string, array{q: string, author: string, serie: string, tag: string, folder: string, library: ?Library}}
     */
    private function criteria(Request $request): array
    {
        $view = $request->query->getString('view');
        $sort = $request->query->getString('sort', $request->cookies->getString(self::SORT_COOKIE));
        $library = $request->query->getString('library');

        return [
            in_array($view, BookWorklist::VIEWS, true) ? $view : BookWorklist::VIEWS[0],
            array_key_exists($sort, BookWorklist::SORTS) ? $sort : 'path',
            [
                'q' => trim($request->query->getString('q')),
                'author' => trim($request->query->getString('author')),
                'serie' => trim($request->query->getString('serie')),
                'tag' => trim($request->query->getString('tag')),
                // As is: a folder name may start or end with a space
                'folder' => $request->query->getString('folder'),
                'library' => array_find($this->libraries->visibleTo($this->user()), static fn (Library $other): bool => (string) $other->getId() === $library),
            ],
        ];
    }

    private function user(): ?User
    {
        $user = $this->getUser();

        return $user instanceof User ? $user : null;
    }
}
