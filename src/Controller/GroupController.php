<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Book;
use App\Entity\Tag;
use App\Entity\User;
use App\Metadata\Tags\TagCatalog;
use App\Metadata\Tags\TagExplorer;
use App\Metadata\Tags\TagUsage;
use App\Repository\BookRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/groups')]
/**
 * @phpstan-import-type GroupType from BookRepository
 */
class GroupController extends AbstractController
{
    private const int TAG_BOOKS = 24;

    public function __construct(private readonly BookRepository $bookRepository, private readonly TagCatalog $catalog, private readonly TagUsage $usage, private readonly TagExplorer $explorer)
    {
    }

    /**
     * Explore the tags: the kinds (genre, place…) and their tags as trees, a tag with its sub-tags and books.
     */
    #[Route('/tags', name: 'app_tags_explore', priority: 1)]
    public function tags(Request $request): Response
    {
        $user = $this->getUser();
        $this->usage->forReader($user instanceof User ? $user : null);
        $explorer = $this->explorer->withoutEmpty();
        $usage = $this->usage;
        $kinds = $this->catalog->kinds();
        $tags = $explorer->byKind();
        $names = $tags['unsorted'];
        foreach ($tags['kinds'] as $inKind) {
            $names += $inKind;
        }
        $kindParam = $request->query->getString('kind');
        $kindId = ctype_digit($kindParam) && isset($kinds[(int) $kindParam]) ? (int) $kindParam : null;
        $tag = $names[Tag::key($request->query->getString('tag'))] ?? null;
        $view = match (true) {
            $tag !== null => 'tag',
            $kindId !== null => 'kind',
            $request->query->getString('view') === 'other' => 'other',
            default => 'overview',
        };

        $parameters = [
            'view' => $view,
            'kinds' => $kinds,
            'tree' => $explorer->tree($tags['kinds'], $tag),
            'other' => $explorer->flatNodes($tags['unsorted'], $tag),
            'otherOpen' => $view === 'other' || ($tag !== null && isset($tags['unsorted'][Tag::key($tag)])),
            'kindStats' => array_map(static fn (array $kind): array => ['tags' => count($tags['kinds'][$kind['id']] ?? []), 'books' => $usage->kindBooks($kind['id'])], $kinds),
            'bookCount' => $this->usage->bookCount(),
            'selectedKind' => $kindId ?? ($tag !== null ? $this->catalog->kindOf($tag) : null),
        ];
        $parameters += match ($view) {
            'tag' => $this->tagPanel((string) $tag, $explorer),
            'kind' => ['kind' => $kinds[(int) $kindId], 'roots' => $explorer->rootTiles($tags['kinds'][(int) $kindId] ?? [])],
            'other' => ['others' => array_map($explorer->tile(...), array_values($tags['unsorted']))],
            default => [
                'sections' => array_map(static fn (array $kind): array => ['kind' => $kind, 'roots' => array_slice($explorer->rootTiles($tags['kinds'][$kind['id']] ?? []), 0, 6)], array_values($kinds)),
                'topOthers' => array_slice($this->byUse(array_map($explorer->tile(...), array_values($tags['unsorted']))), 0, 30),
                'otherCount' => count($tags['unsorted']),
            ],
        };

        return $this->render('group/tags.html.twig', $parameters);
    }

    #[Route('/{type}/{letter}', name: 'app_groups')]
    public function groups(Request $request, string $type, string $letter = 'a'): Response
    {
        if ($type === 'tags') {
            return $this->redirectToRoute('app_tags_explore', array_filter(['tag' => $request->query->getString('search')], static fn (string $value): bool => $value !== ''));
        }
        $group = [];
        $letter = strtolower($letter);
        if (strlen($letter) !== 1 || !ctype_alpha($letter)) {
            return $this->redirectToRoute('app_groups', ['type' => $type, 'letter' => 'a']);
        }

        switch ($type) {
            case 'authors':
                $group = $this->bookRepository->getAllAuthors();
                break;
            case 'tags':
                $group = $this->bookRepository->getAllTags();
                break;
            case 'publisher':
                $group = $this->bookRepository->getAllPublishers();
                break;
            case 'serie':
                $group = $this->bookRepository->getAllSeries();
                break;
        }
        $search = $request->request->getString('search', $request->query->getString('search'));
        $group = match ($search) {
            default => array_filter(
                $group,
                /* @var GroupType $item */
                static fn (array $item): bool => str_contains(strtolower((string) $item['item']), strtolower($search))
            ),
            '' => array_filter(
                $group,
                /* @var GroupType $item */
                static fn (array $item): bool => str_starts_with(strtolower((string) $item['item']), $letter)
            ),
        };

        return $this->render('group/index.html.twig', [
            'group' => $group,
            'letter' => $letter,
            'type' => $type,
            'search' => $search,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function tagPanel(string $name, TagExplorer $explorer): array
    {
        $ids = $this->usage->bookIds($name, self::TAG_BOOKS);
        $books = $ids === [] ? [] : $this->bookRepository->findBy(['id' => $ids]);
        usort($books, static fn (Book $a, Book $b): int => array_search($a->getId(), $ids, true) <=> array_search($b->getId(), $ids, true));

        return [
            'tag' => [
                'name' => $name,
                'kind' => $this->catalog->kind($this->catalog->kindOf($name)),
                'ancestors' => $this->catalog->ancestors($name),
                'total' => $this->usage->total($name),
                'finished' => $this->usage->finished($name),
                'children' => $explorer->childTiles($name),
            ],
            'books' => $books,
        ];
    }

    /**
     * @template T of array{total: int, name: string}
     *
     * @param list<T> $tiles
     *
     * @return list<T>
     */
    private function byUse(array $tiles): array
    {
        usort($tiles, static fn (array $a, array $b): int => [$b['total'], $a['name']] <=> [$a['total'], $b['name']]);

        return $tiles;
    }
}
