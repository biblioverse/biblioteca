<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Book;
use App\Entity\Tag;
use App\Entity\TagKind;
use App\Metadata\Tags\TagCatalog;
use App\Metadata\Tags\TagEditor;
use App\Repository\BookRepository;
use Biblioverse\TypesenseBundle\Indexer\IndexerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Librarians organise the tags: kinds (genre, place…), with rules, and tags nested under others.
 */
#[Route('/librarian/tags')]
#[IsGranted('ROLE_ADMIN')]
class TagController extends AbstractController
{
    public const int PER_PAGE = 50;
    public const int REINDEX_BATCH = 200;
    /** Set when the kinds' rules changed: the "missing" and "several" search marks of every book are outdated */
    private const string REINDEX_NEEDED = 'tags.reindex_needed';

    public function __construct(
        private readonly TagCatalog $catalog,
        private readonly TagEditor $editor,
        private readonly BookRepository $bookRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator,
        private readonly CacheItemPoolInterface $cache,
        private readonly IndexerInterface $indexer,
    ) {
    }

    #[Route('', name: 'app_tags', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $kinds = $this->catalog->kinds();
        $view = $request->query->getString('view', 'unsorted');
        $kindId = ctype_digit($view) && isset($kinds[(int) $view]) ? (int) $view : null;
        $search = mb_strtolower(trim($request->query->getString('q')));
        $page = max(1, $request->query->getInt('page', 1));

        // How many books use each tag, by key (numeric tags become int keys)
        /** @var array<int|string, int> $counts */
        $counts = [];
        /** @var array<int|string, string> $names */
        $names = [];
        foreach ($this->bookRepository->getAllTags() as $item) {
            if ($item['item'] === null || trim($item['item']) === '') {
                continue;
            }
            $key = Tag::key($item['item']);
            $counts[$key] = ($counts[$key] ?? 0) + $item['bookCount'];
            $names[$key] ??= $item['item'];
        }
        foreach ($this->catalog->all() as $key => $entry) {
            $names[$key] = $entry['name'];
        }

        $unsorted = [];
        $byKind = [];
        foreach ($names as $key => $name) {
            $kind = $this->catalog->kindOf($name);
            if ($kind !== null && isset($kinds[$kind])) {
                $byKind[$kind][] = (string) $key;
            } else {
                $unsorted[] = (string) $key;
            }
        }

        /** @var list<array{name: string, books: int, depth: int, kind: ?int, parent: ?string, isParent: bool}> $rows */
        $rows = [];
        $total = 0;
        if ($kindId === null) {
            $keys = array_values(array_filter($unsorted, static fn (string $key): bool => $search === '' || str_contains($key, $search)));
            usort($keys, static fn (string $a, string $b): int => [$counts[$b] ?? 0, $a] <=> [$counts[$a] ?? 0, $b]);
            $total = count($keys);
            foreach (array_slice($keys, ($page - 1) * self::PER_PAGE, self::PER_PAGE) as $key) {
                $rows[] = $this->row($names[$key], $counts[$key] ?? 0, 0);
            }
        } else {
            // The kind's tree: sub-tags under their parent
            $keys = $byKind[$kindId] ?? [];
            $inKind = array_flip($keys);
            $add = function (array $level, int $depth) use (&$add, &$rows, $names, $counts, $inKind): void {
                sort($level);
                foreach ($level as $key) {
                    $rows[] = $this->row($names[$key], $counts[$key] ?? 0, $depth);
                    $add(array_values(array_filter(array_map(Tag::key(...), $this->catalog->children($names[$key])), static fn (string $child): bool => isset($inKind[$child]))), $depth + 1);
                }
            };
            $add(array_values(array_filter($keys, function (string $key) use ($names, $inKind): bool {
                $parent = $this->catalog->get($names[$key])['parent'] ?? null;

                return $parent === null || !isset($inKind[$parent]);
            })), 0);
            if ($search !== '') {
                $matching = [];
                foreach ($rows as $row) {
                    if (str_contains(mb_strtolower($row['name']), $search)) {
                        $matching[] = $row;
                    }
                }
                $rows = $matching;
            }
            $total = count($rows);
        }

        $parents = [];
        foreach ($this->catalog->all() as $entry) {
            if ($entry['kind'] !== null && isset($kinds[$entry['kind']])) {
                $parents[] = ['name' => $entry['name'], 'kind' => $kinds[$entry['kind']]['name']];
            }
        }

        return $this->render('tag/index.html.twig', [
            'kinds' => $kinds,
            'kindCounts' => array_map(count(...), $byKind),
            'unsortedCount' => count($unsorted),
            'view' => $kindId ?? 'unsorted',
            'kind' => $kindId !== null ? $kinds[$kindId] : null,
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'perPage' => self::PER_PAGE,
            'search' => $request->query->getString('q'),
            'parents' => $parents,
            'reindexNeeded' => $this->cache->getItem(self::REINDEX_NEEDED)->isHit(),
            'bookCount' => $this->bookRepository->count(),
        ]);
    }

    /**
     * Saves the changed rows of a list: kind and parent of each tag, and an optional new tag.
     */
    #[Route('/save', name: 'app_tags_save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        $this->checkToken($request);
        $payload = $request->getPayload()->all();
        $tags = is_array($payload['tag'] ?? null) ? $payload['tag'] : [];
        $changed = 0;
        foreach ($tags as $i => $name) {
            $kind = $this->field($payload, 'kind', $i);
            $parent = $this->field($payload, 'parent', $i);
            if (!is_string($name) || ($kind === $this->field($payload, 'origKind', $i) && $parent === $this->field($payload, 'origParent', $i))) {
                continue;
            }
            $changed += $this->assign($name, $kind, $parent) ? 1 : 0;
        }
        $new = trim($request->getPayload()->getString('newTag'));
        if ($new !== '') {
            $changed += $this->assign($new, $request->getPayload()->getString('newKind'), $request->getPayload()->getString('newParent')) ? 1 : 0;
        }
        if ($changed > 0) {
            $this->addFlash('success', $this->translator->trans('tags.saved', ['count' => $changed]));
        }

        return $this->redirectBack($request);
    }

    #[Route('/forget', name: 'app_tags_forget', methods: ['POST'])]
    public function forget(Request $request): Response
    {
        $this->checkToken($request);
        $this->editor->delete($request->getPayload()->getString('forget'));

        return $this->redirectBack($request);
    }

    /**
     * Saves the kinds: names, rules and order; adds one; deletes the checked ones.
     */
    #[Route('/kinds', name: 'app_tags_kinds', methods: ['POST'])]
    public function kinds(Request $request): Response
    {
        $this->checkToken($request);
        $payload = $request->getPayload()->all();
        $rulesChanged = false;
        $repository = $this->entityManager->getRepository(TagKind::class);
        $names = is_array($payload['kindName'] ?? null) ? $payload['kindName'] : [];
        $position = 0;
        foreach ($names as $id => $name) {
            $kind = $repository->find((int) $id);
            if (!$kind instanceof TagKind || !is_string($name)) {
                continue;
            }
            if (isset($payload['kindDelete'][$id])) {
                $rulesChanged = $rulesChanged || $kind->isRequired() || $kind->isSingle();
                $this->editor->deleteKind($kind);
                continue;
            }
            $required = isset($payload['kindRequired'][$id]);
            $single = isset($payload['kindSingle'][$id]);
            $rulesChanged = $rulesChanged || $required !== $kind->isRequired() || $single !== $kind->isSingle();
            if (trim($name) !== '') {
                $kind->setName($name);
            }
            $kind->setRequired($required)->setSingle($single)->setPosition($position++);
        }
        $new = trim($request->getPayload()->getString('newKindName'));
        if ($new !== '') {
            $required = $request->getPayload()->getBoolean('newKindRequired');
            $single = $request->getPayload()->getBoolean('newKindSingle');
            $this->entityManager->persist(new TagKind($new, $required, $single, $position));
            $rulesChanged = $rulesChanged || $required || $single;
        }
        $this->entityManager->flush();
        $this->catalog->reset();
        if ($rulesChanged) {
            $this->cache->save($this->cache->getItem(self::REINDEX_NEEDED)->set(true));
        }
        $this->addFlash('success', $this->translator->trans('tags.kinds-saved'));

        return $this->redirectToRoute('app_tags');
    }

    /**
     * Re-indexes the next books after a change of the kinds' rules: the page calls it again until it is done.
     */
    #[Route('/reindex', name: 'app_tags_reindex', methods: ['POST'])]
    public function reindex(Request $request): JsonResponse
    {
        $this->checkToken($request);
        $after = $request->getPayload()->getInt('after');
        /** @var list<Book> $books */
        $books = $this->entityManager->createQueryBuilder()->select('b')->from(Book::class, 'b')
            ->where('b.id > :after')->setParameter('after', $after)
            ->orderBy('b.id')->setMaxResults(self::REINDEX_BATCH)
            ->getQuery()->getResult();
        foreach ($books as $book) {
            $this->indexer->indexEntity($book);
        }
        $last = $books === [] ? null : end($books)->getId();
        if (count($books) < self::REINDEX_BATCH) {
            $this->cache->deleteItem(self::REINDEX_NEEDED);
            $last = null;
        }

        return new JsonResponse(['done' => count($books), 'next' => $last]);
    }

    /**
     * @return array{name: string, books: int, depth: int, kind: ?int, parent: ?string, isParent: bool}
     */
    private function row(string $name, int $books, int $depth): array
    {
        $entry = $this->catalog->get($name);
        $parent = $entry['parent'] ?? null;

        return [
            'name' => $name,
            'books' => $books,
            'depth' => $depth,
            'kind' => $entry['kind'] ?? null,
            'parent' => $parent !== null ? $this->catalog->get($parent)['name'] ?? null : null,
            'isParent' => $this->catalog->isParent($name),
        ];
    }

    private function assign(string $name, string $kindId, string $parent): bool
    {
        $kind = ctype_digit($kindId) ? $this->entityManager->find(TagKind::class, (int) $kindId) : null;
        try {
            $this->editor->assign($name, $kind, trim($parent) === '' ? null : $parent);

            return true;
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('danger', $e->getMessage());

            return false;
        }
    }

    /**
     * @param array<mixed> $payload
     */
    private function field(array $payload, string $name, int|string $index): string
    {
        $value = is_array($payload[$name] ?? null) ? $payload[$name][$index] ?? '' : '';

        return is_string($value) ? trim($value) : '';
    }

    private function redirectBack(Request $request): Response
    {
        $parameters = array_filter([
            'view' => $request->getPayload()->getString('view'),
            'q' => $request->getPayload()->getString('q'),
            'page' => $request->getPayload()->getInt('page', 1),
        ], static fn (string|int $value): bool => !in_array($value, ['', 1, 'unsorted'], true));

        return $this->redirectToRoute('app_tags', $parameters);
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid('tags', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }
    }
}
