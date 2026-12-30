<?php

namespace App\Twig\Components;

use App\Entity\Library;
use App\Entity\Shelf;
use App\Entity\User;
use App\Library\Libraries;
use App\Metadata\Tags\TagCatalog;
use App\Service\Search\Group\GroupSearch;
use App\Service\Search\SearchCriteria;
use App\Service\Search\SearchHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * The results page (/all): text search, facet filters, sorting and pagination, all driven by the UI.
 */
#[AsLiveComponent(method: 'get')]
class BookSearch
{
    use DefaultActionTrait;
    use ComponentToolsTrait;

    public const array PER_PAGE_OPTIONS = [20, 50, 100];

    #[LiveProp(writable: true, onUpdated: 'resetPage', url: true)]
    public string $query = '';

    /**
     * @var array<string, list<string>>
     */
    #[LiveProp(writable: true, onUpdated: 'resetPage', url: true)]
    public array $filters = [];

    #[LiveProp(writable: true, onUpdated: 'resetPage', url: true)]
    public string $sort = '';

    #[LiveProp(writable: true, onUpdated: 'resetPage', url: true)]
    public int $perPage = 20;

    #[LiveProp(writable: true, onUpdated: 'resetPage', url: true)]
    public bool $showHidden = false;

    #[LiveProp(writable: true, url: true)]
    public int $page = 1;

    #[LiveProp(writable: true)]
    public string $shelfname = '';

    /**
     * @var array{books: array, facets: list<array{field: string, label: string, counts: list<array{value: string, label: string, translate: bool, count: int, active: bool, indent?: int}>}>, groups: array<string, list<array<string, mixed>>>, highlights: array<int, array<string, string>>, pagination: array, found: int}|null
     */
    private ?array $results = null;

    public function __construct(
        protected RequestStack $requestStack,
        protected SearchHelper $searchHelper,
        protected Security $security,
        protected EntityManagerInterface $manager,
        protected GroupSearch $groupSearch,
        protected TagCatalog $tagCatalog,
        protected Libraries $libraries,
    ) {
    }

    private function getUser(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }

    #[PostMount]
    public function postMount(): void
    {
        // Links from older versions (bookmarks, shelves) carry a raw Typesense filter
        $request = $this->requestStack->getCurrentRequest();
        $legacyFilter = $request instanceof Request ? $request->query->getString('filterQuery') : '';
        if ($legacyFilter !== '' && $this->filters === []) {
            $this->filters = SearchCriteria::filtersFromFilterQuery($legacyFilter, $this->getUser()?->getId()) ?? [];
        }
    }

    public function resetPage(): void
    {
        $this->page = 1;
    }

    public function getCriteria(): SearchCriteria
    {
        return new SearchCriteria($this->query, $this->filters, $this->sort);
    }

    /**
     * Current state, shared with the search palette through the browser session storage.
     *
     * @return array{query: string, filters: array<string, list<string>>}
     */
    public function getState(): array
    {
        $criteria = $this->getCriteria();

        return ['query' => $criteria->query, 'filters' => $criteria->filters];
    }

    #[LiveAction]
    public function toggleFilter(#[LiveArg] string $field, #[LiveArg] string $value): void
    {
        $criteria = $this->getCriteria();
        if ($field === 'tags' && !$criteria->hasFilter($field, $value)) {
            // Drilling down: a sub-tag replaces its selected parents, a parent its selected sub-tags
            $related = array_map(mb_strtolower(...), [...$this->tagCatalog->ancestors($value), ...$this->tagCatalog->descendants($value)]);
            $criteria = new SearchCriteria($criteria->query, ['tags' => array_values(array_filter($criteria->filters['tags'] ?? [], static fn (string $tag): bool => !in_array(mb_strtolower($tag), $related, true)))] + $criteria->filters, $criteria->sort);
        }
        $this->filters = $criteria->withToggledFilter($field, $value)->filters;
        $this->page = 1;
    }

    #[LiveAction]
    public function clearFilters(): void
    {
        $this->filters = [];
        $this->page = 1;
    }

    #[LiveAction]
    public function clearAll(): void
    {
        $this->query = '';
        $this->filters = [];
        $this->page = 1;
    }

    #[LiveAction]
    public function replaceSort(#[LiveArg] string $value): void
    {
        $this->sort = $value;
        $this->page = 1;
    }

    #[LiveAction]
    public function replacePerPage(#[LiveArg] int $value): void
    {
        $this->perPage = in_array($value, self::PER_PAGE_OPTIONS, true) ? $value : self::PER_PAGE_OPTIONS[0];
        $this->page = 1;
    }

    #[LiveAction]
    public function goToPage(#[LiveArg] int $value): void
    {
        $this->page = max(1, $value);
    }

    /**
     * Label of an active filter: translation key and whether to translate it.
     *
     * @return array{field: string, value: string, translate: bool}
     */
    public function filterLabel(string $field, string $value): array
    {
        if ($field === 'library') {
            // Not the name of a library hidden from the reader
            $library = array_find($this->libraries->visibleTo($this->getUser()), static fn (Library $library): bool => (string) $library->getId() === $value);

            return ['field' => SearchCriteria::fieldLabelKey($field), 'value' => $library?->getName() ?? $value, 'translate' => false];
        }
        $key = SearchCriteria::valueLabelKey($field, $value);

        return ['field' => SearchCriteria::fieldLabelKey($field), 'value' => $key ?? $value, 'translate' => $key !== null];
    }

    public function isTextQuery(): bool
    {
        return SearchHelper::isTextQuery($this->query);
    }

    /**
     * Computed once per render, after all props and actions are applied.
     *
     * @return array{books: array, facets: list<array{field: string, label: string, counts: list<array{value: string, label: string, translate: bool, count: int, active: bool, indent?: int}>}>, groups: array<string, list<array<string, mixed>>>, highlights: array<int, array<string, string>>, pagination: array, found: int}
     */
    public function getResults(): array
    {
        if ($this->results !== null) {
            return $this->results;
        }
        $criteria = $this->getCriteria();
        $user = $this->getUser();

        $this->searchHelper->prepareCriteria($criteria, $this->perPage, $this->page, $user?->getId(), !$this->showHidden)->execute();

        $pagination = $this->searchHelper->getPagination();

        return $this->results = [
            'books' => $this->searchHelper->getBooks(),
            'facets' => $this->searchHelper->getFacetGroups($criteria, $user?->getId()),
            // Matching authors and series, above the books on the first page
            'groups' => $this->page === 1 ? $this->groupSearch->search($criteria->query, 6, $user) : [],
            'highlights' => $this->searchHelper->getHighlights(),
            'pagination' => $pagination,
            'found' => is_int($pagination['total'] ?? null) ? $pagination['total'] : 0,
        ];
    }

    #[LiveAction]
    public function save(): void
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new \LogicException('User must be logged in');
        }
        $criteria = $this->getCriteria();

        $shelf = new Shelf();
        $shelf->setName($this->shelfname);
        $shelf->setUser($user);
        // A non-null query string is what makes a shelf dynamic
        $shelf->setQueryString($criteria->query);
        $shelf->setQueryFilter($criteria->toFilterBy($user->getId(), $this->tagCatalog->filterGroup(...)));
        $shelf->setQueryOrder($criteria->sort === '' ? null : $criteria->sort);
        $this->manager->persist($shelf);
        $this->manager->flush();
        $this->shelfname = '';
        $this->dispatchBrowserEvent('manager:flush');
    }
}
