<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Book;
use App\Entity\Tag;
use App\Entity\TagKind;
use App\Metadata\BookListMerger;
use App\Metadata\Tags\TagCatalog;
use App\Metadata\Tags\TagEditor;
use App\Metadata\Tags\TagExplorer;
use App\Metadata\Tags\TagUsage;
use App\Repository\BookRepository;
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
    private const int SAMPLE_BOOKS = 12;
    public const int REINDEX_BATCH = 1000;
    /** Set when the kinds' rules changed: the "missing" and "several" search marks of every book are outdated */
    private const string REINDEX_NEEDED = 'tags.reindex_needed';

    public function __construct(
        private readonly TagCatalog $catalog,
        private readonly TagEditor $editor,
        private readonly TagUsage $usage,
        private readonly TagExplorer $explorer,
        private readonly BookRepository $bookRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator,
        private readonly CacheItemPoolInterface $cache,
        private readonly BookListMerger $merger,
    ) {
    }

    /**
     * The tags explorer: kinds and their tag trees on the side; an overview, a kind, a tag or the tags to sort in the panel.
     */
    #[Route('', name: 'app_tags', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $kinds = $this->catalog->kinds();
        $kindParam = $request->query->getString('kind');
        $tagParam = trim($request->query->getString('tag'));
        $kindId = ctype_digit($kindParam) && isset($kinds[(int) $kindParam]) ? (int) $kindParam : null;

        $tags = $this->explorer->byKind();
        $byKind = $tags['kinds'];
        $unsorted = $tags['unsorted'];
        $names = $unsorted;
        foreach ($byKind as $inKind) {
            $names += $inKind;
        }

        $tag = null;
        if ($tagParam !== '' && isset($names[Tag::key($tagParam)])) {
            $tag = $names[Tag::key($tagParam)];
        }
        $view = match (true) {
            $tag !== null => 'tag',
            $kindId !== null => 'kind',
            $request->query->getString('view') === 'unsorted' || $tagParam !== '' => 'unsorted',
            default => 'overview',
        };
        $selectedKind = $kindId ?? ($tag !== null ? $this->catalog->kindOf($tag) : null);

        $parameters = [
            'view' => $view,
            'kinds' => $kinds,
            'kindStats' => array_map(fn (array $kind): array => [
                'tags' => count($byKind[$kind['id']] ?? []),
                'books' => $this->usage->kindBooks($kind['id']),
            ], $kinds),
            'bookCount' => $this->usage->bookCount(),
            'unsortedCount' => count($unsorted),
            'tree' => $this->explorer->tree($byKind, $tag),
            'selectedKind' => $selectedKind,
            'selectedTag' => $tag,
            'parents' => $this->parentChoices($kinds),
            'reindexNeeded' => $this->cache->getItem(self::REINDEX_NEEDED)->isHit(),
        ];

        return $this->render('tag/index.html.twig', $parameters + match ($view) {
            'tag' => $this->tagPanel((string) $tag),
            'kind' => ['kind' => $kinds[(int) $kindId], 'roots' => $this->explorer->rootTiles($byKind[(int) $kindId] ?? [])],
            'unsorted' => $this->unsortedPanel($request, $unsorted),
            default => $this->overviewPanel($names),
        });
    }

    /**
     * Renames a tag on every book, or merges it into another one: the kept tag keeps its kind and sub-tags.
     */
    #[Route('/rename', name: 'app_tags_rename', methods: ['POST'])]
    public function rename(Request $request): Response
    {
        $this->checkToken($request);
        $tag = trim($request->getPayload()->getString('tag'));
        $into = Book::normalizeTag($request->getPayload()->getString('into'));
        if ($tag === '' || $into === '') {
            return $this->redirectToRoute('app_tags', $tag === '' ? [] : ['tag' => $tag]);
        }
        $books = $this->editor->deferred(fn (): array => $this->merger->mergeTags([$tag], $into));
        $this->addFlash('success', $this->translator->trans('tags.renamed', ['tag' => $tag, 'into' => $into, 'count' => count($books)]));

        return $this->redirectToRoute('app_tags', ['tag' => $into]);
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
        $new = trim($request->getPayload()->getString('newTag'));
        // One re-index of the affected books for the whole list
        $changed = $this->editor->deferred(function () use ($tags, $payload, $new, $request): int {
            $changed = 0;
            foreach ($tags as $i => $name) {
                $kind = $this->field($payload, 'kind', $i);
                $parent = $this->field($payload, 'parent', $i);
                if (!is_string($name) || ($kind === $this->field($payload, 'origKind', $i) && $parent === $this->field($payload, 'origParent', $i))) {
                    continue;
                }
                $changed += $this->assign($name, $kind, $parent) ? 1 : 0;
            }
            if ($new !== '') {
                $changed += $this->assign($new, $request->getPayload()->getString('newKind'), $request->getPayload()->getString('newParent')) ? 1 : 0;
            }

            return $changed;
        });
        if ($changed > 0) {
            $this->addFlash('success', $this->translator->trans('tags.saved', ['count' => $changed]));
        }

        return $this->redirectBack($request);
    }

    /**
     * Deletes a tag: removed from every book and from the tree (its sub-tags move up).
     */
    #[Route('/delete', name: 'app_tags_delete', methods: ['POST'])]
    public function delete(Request $request): Response
    {
        $this->checkToken($request);
        $tag = trim($request->getPayload()->getString('delete'));
        if ($tag !== '') {
            $books = $this->merger->mergeTags([$tag], null);
            $this->editor->delete($tag);
            $this->addFlash('success', $this->translator->trans('tags.deleted', ['tag' => $tag, 'count' => count($books)]));
            // Not back to the page of the deleted tag
            $request->request->remove('back');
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
                $rulesChanged = $rulesChanged || $kind->isRequired() || $kind->isSingle() || $kind->isLeafOnly();
                $this->editor->deleteKind($kind);
                continue;
            }
            $required = isset($payload['kindRequired'][$id]);
            $single = isset($payload['kindSingle'][$id]);
            $leafOnly = isset($payload['kindLeafOnly'][$id]);
            $rulesChanged = $rulesChanged || $required !== $kind->isRequired() || $single !== $kind->isSingle() || $leafOnly !== $kind->isLeafOnly();
            if (trim($name) !== '') {
                $kind->setName($name);
            }
            $kind->setRequired($required)->setSingle($single)->setLeafOnly($leafOnly)->setPosition($position++);
        }
        $new = trim($request->getPayload()->getString('newKindName'));
        if ($new !== '') {
            $required = $request->getPayload()->getBoolean('newKindRequired');
            $single = $request->getPayload()->getBoolean('newKindSingle');
            $leafOnly = $request->getPayload()->getBoolean('newKindLeafOnly');
            $this->entityManager->persist((new TagKind($new, $required, $single, $position))->setLeafOnly($leafOnly));
            $rulesChanged = $rulesChanged || $required || $single || $leafOnly;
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
        $batch = $this->editor->reindexAll($request->getPayload()->getInt('after'), self::REINDEX_BATCH);
        if ($batch['last'] === null) {
            $this->cache->deleteItem(self::REINDEX_NEEDED);
        }

        return new JsonResponse(['done' => $batch['done'], 'next' => $batch['last']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function tagPanel(string $name): array
    {
        $entry = $this->catalog->get($name);
        $ids = $this->usage->bookIds($name, self::SAMPLE_BOOKS);
        $books = $ids === [] ? [] : $this->bookRepository->findBy(['id' => $ids]);
        usort($books, static fn (Book $a, Book $b): int => array_search($a->getId(), $ids, true) <=> array_search($b->getId(), $ids, true));
        $parent = $entry['parent'] ?? null;

        return [
            'tag' => [
                'name' => $name,
                'kind' => $this->catalog->kind($entry['kind'] ?? null),
                'parent' => $parent !== null ? $this->catalog->get($parent)['name'] ?? null : null,
                'ancestors' => $this->catalog->ancestors($name),
                'direct' => $this->usage->direct($name),
                'total' => $this->usage->total($name),
                'isParent' => $this->catalog->isParent($name),
                'subtagsOnly' => $this->catalog->mustUseSubtag($name),
                'known' => $entry !== null,
                'children' => $this->explorer->childTiles($name),
            ],
            'books' => $books,
        ];
    }

    /**
     * Tags without a kind, the most used first.
     *
     * @param array<string, string> $unsorted names by key
     *
     * @return array<string, mixed>
     */
    private function unsortedPanel(Request $request, array $unsorted): array
    {
        $search = mb_strtolower(trim($request->query->getString('q')));
        $page = max(1, $request->query->getInt('page', 1));
        $names = array_values(array_filter($unsorted, static fn (string $name): bool => $search === '' || str_contains(mb_strtolower($name), $search)));
        usort($names, fn (string $a, string $b): int => [$this->usage->direct($b), $a] <=> [$this->usage->direct($a), $b]);
        $rows = [];
        foreach (array_slice($names, ($page - 1) * self::PER_PAGE, self::PER_PAGE) as $name) {
            $entry = $this->catalog->get($name);
            $parent = $entry['parent'] ?? null;
            $rows[] = [
                'name' => $name,
                'books' => $this->usage->direct($name),
                'kind' => $entry['kind'] ?? null,
                'parent' => $parent !== null ? $this->catalog->get($parent)['name'] ?? null : null,
                'isParent' => $this->catalog->isParent($name),
            ];
        }

        return ['rows' => $rows, 'total' => count($names), 'page' => $page, 'perPage' => self::PER_PAGE, 'search' => $request->query->getString('q')];
    }

    /**
     * @param array<int|string, string> $names every tag, by key
     *
     * @return array<string, mixed>
     */
    private function overviewPanel(array $names): array
    {
        // Parent tags the books still use: they should get one of the sub-tags
        $parentsUsed = [];
        foreach ($names as $name) {
            if ($this->catalog->mustUseSubtag($name) && $this->usage->direct($name) > 0) {
                $parentsUsed[] = ['name' => $name, 'books' => $this->usage->direct($name)];
            }
        }
        usort($parentsUsed, static fn (array $a, array $b): int => [$b['books'], $a['name']] <=> [$a['books'], $b['name']]);

        return ['parentsUsed' => $parentsUsed];
    }

    /**
     * @param array<int, array{id: int, name: string, required: bool, single: bool, leafOnly: bool}> $kinds
     *
     * @return list<array{name: string, kind: string}>
     */
    private function parentChoices(array $kinds): array
    {
        $parents = [];
        foreach ($this->catalog->all() as $entry) {
            if ($entry['kind'] !== null && isset($kinds[$entry['kind']])) {
                $parents[] = ['name' => $entry['name'], 'kind' => $kinds[$entry['kind']]['name']];
            }
        }

        return $parents;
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
            'kind' => $request->getPayload()->getString('backKind'),
            'tag' => $request->getPayload()->getString('back'),
            'q' => $request->getPayload()->getString('q'),
            'page' => $request->getPayload()->getInt('page', 1),
        ], static fn (string|int $value): bool => !in_array($value, ['', 1, 'overview'], true));

        return $this->redirectToRoute('app_tags', $parameters);
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid('tags', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }
    }
}
