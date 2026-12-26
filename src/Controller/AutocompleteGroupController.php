<?php

namespace App\Controller;

use App\Entity\Tag;
use App\Entity\User;
use App\Metadata\Tags\TagCatalog;
use App\Repository\BookRepository;
use App\Security\BookAccess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @phpstan-type GroupType array{ item:string, slug:string, bookCount:int, booksFinished:int, lastBookIndex:int }
 */
class AutocompleteGroupController extends AbstractController
{
    public function __construct(private readonly BookRepository $bookRepository, private readonly TagCatalog $tagCatalog, private readonly BookAccess $bookAccess)
    {
    }

    #[Route('/autocomplete/group/{type}', name: 'app_autocomplete_group')]
    public function index(Request $request, string $type): Response
    {
        $query = $request->query->get('query');
        if (!is_string($query)) {
            return new JsonResponse(['results' => []]);
        }

        $json = ['results' => []];

        if ($type === 'tags') {
            return new JsonResponse(['results' => $this->tags($query, $request->query->get('create', true) === true, $request->query->getBoolean('parents'))]);
        }

        /** @var array<GroupType> $group */
        $group = match ($type) {
            'serie' => $this->bookRepository->getAllSeries(),
            'authors' => $this->bookRepository->getAllAuthors(),
            'tags' => $this->bookRepository->getAllTags(),
            'publisher' => $this->bookRepository->getAllPublishers(),
            default => [],
        };

        $exactmatch = false;

        if ($type !== 'authors' && $query === '' && $request->query->get('create', true) !== true) {
            $json['results'][] = ['value' => 'no_'.$type, 'text' => '[No '.$type.' defined]'];
        }
        foreach ($group as $item) {
            if (!str_contains(strtolower($item['item']), strtolower($query))) {
                continue;
            }
            if (strtolower($item['item']) === strtolower($query)) {
                $exactmatch = true;
            }
            $json['results'][] = ['value' => $item['item'], 'text' => $item['item']];
        }

        if (!$exactmatch && strlen($query) > 2 && $request->query->get('create', true) === true) {
            $json['results'][] = ['value' => $query, 'text' => 'New: '.$query];
        }

        return new JsonResponse($json);
    }

    /**
     * Tags used on books and tags of the catalog, the most used first. Parent tags are left out: books get their sub-tags.
     *
     * @return list<array{value: string, text: string}>
     */
    /**
     * @param bool $parents offer every parent tag (allowed tags of a user), not only the tags books should get
     */
    private function tags(string $query, bool $create, bool $parents = false): array
    {
        /** @var array<int|string, array{name: string, count: int}> $counts numeric tags become int keys */
        $counts = [];
        foreach ($this->bookRepository->getAllTags() as $item) {
            if ($item['item'] === null) {
                continue;
            }
            $key = Tag::key($item['item']);
            $counts[$key] = ['name' => $counts[$key]['name'] ?? $item['item'], 'count' => ($counts[$key]['count'] ?? 0) + $item['bookCount']];
        }
        $user = $this->getUser();
        foreach ($this->bookAccess->catalogTags($user instanceof User ? $user : null, array_column($counts, 'name')) as $key => $entry) {
            $counts[$key] ??= ['name' => $entry['name'], 'count' => 0];
        }
        uasort($counts, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        $needle = mb_strtolower(trim($query));
        $results = [];
        $exact = false;
        foreach ($counts as $key => $entry) {
            if ((!$parents && $this->tagCatalog->mustUseSubtag($entry['name'])) || ($needle !== '' && !str_contains((string) $key, $needle))) {
                continue;
            }
            $exact = $exact || (string) $key === $needle;
            $kind = $this->tagCatalog->kind($this->tagCatalog->kindOf($entry['name']));
            $path = implode(' › ', [...$this->tagCatalog->ancestors($entry['name']), $entry['name']]);
            $results[] = ['value' => $entry['name'], 'text' => $kind !== null ? $path.' · '.$kind['name'] : $path];
        }
        if (!$exact && mb_strlen($needle) > 2 && $create) {
            $results[] = ['value' => trim($query), 'text' => 'New: '.trim($query)];
        }

        return $results;
    }
}
