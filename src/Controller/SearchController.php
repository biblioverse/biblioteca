<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\Search\Group\GroupSearch;
use App\Service\Search\SearchCriteria;
use App\Service\Search\SearchHelper;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

class SearchController extends AbstractController
{
    public const int PALETTE_PAGE_SIZE = 20;

    public function __construct(
        private readonly SearchHelper $searchHelper,
        private readonly GroupSearch $groupSearch,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Results for the search palette: pre-rendered result rows and the facets to refine the search.
     */
    #[Route('/search/palette', name: 'app_search_palette', methods: ['GET'])]
    public function palette(Request $request): JsonResponse
    {
        $criteria = SearchCriteria::fromRequest($request);
        $page = max(1, $request->query->getInt('page', 1));
        $user = $this->getUser();
        $user = $user instanceof User ? $user : null;

        $this->searchHelper
            ->prepareCriteria($criteria, self::PALETTE_PAGE_SIZE, $page, $user?->getId())
            ->execute();

        // Matching authors and series come first, on the first page only
        $groups = [];
        if ($page === 1) {
            foreach ($this->groupSearch->search($criteria->query, 3, $user) as $type => $hits) {
                $groups[] = [
                    'type' => $type,
                    'label' => $this->translator->trans('search.palette.group.'.$type),
                    'items' => array_map(fn (array $hit) => $this->renderView('search/_palette_group_item.html.twig', ['hit' => $hit]), $hits),
                ];
            }
        }

        $highlights = $this->searchHelper->getHighlights();
        $items = [];
        foreach ($this->searchHelper->getBooks() as $book) {
            $items[] = $this->renderView('search/_palette_item.html.twig', [
                'book' => $book,
                'highlights' => $highlights[(int) $book->getId()] ?? [],
            ]);
        }

        $pagination = $this->searchHelper->getPagination();

        $facets = [];
        foreach ($this->searchHelper->getFacetGroups($criteria, $user?->getId()) as $group) {
            $facets[] = [
                'field' => $group['field'],
                'label' => $this->translator->trans($group['label']),
                'counts' => array_map(fn (array $count) => [
                    'value' => $count['value'],
                    'label' => $count['translate'] ? $this->translator->trans($count['label']) : $count['label'],
                    'count' => $count['count'],
                    'active' => $count['active'],
                ], $group['counts']),
            ];
        }

        return $this->json([
            'found' => $pagination['total'],
            'page' => $page,
            'hasMore' => $pagination['nextPage'] !== null,
            'groups' => $groups,
            'items' => $items,
            'facets' => $facets,
            'allUrl' => $this->generateUrl('app_allbooks', $criteria->toUrlParameters()),
            'allLabel' => $this->translator->trans('search.palette.see-all', ['count' => $pagination['total']]),
        ]);
    }
}
