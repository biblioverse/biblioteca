<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Entity\User;
use App\Mcp\BookView;
use App\Service\Search\SearchCriteria;
use App\Service\Search\SearchHelper;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Symfony\Bundle\SecurityBundle\Security;

class SearchBooksTool
{
    public function __construct(
        private readonly SearchHelper $searchHelper,
        private readonly BookView $bookView,
        private readonly Security $security,
    ) {
    }

    /**
     * @param list<string> $authors
     * @param list<string> $series
     * @param list<string> $tags
     * @param list<string> $status
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'search_books',
        description: 'Search the library. Text matches titles, authors, series, tags and summaries (typos tolerated); the filters are exact values, as returned by the other tools. Results are sorted by relevance.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function __invoke(
        #[Schema(description: 'Words to search for; empty for every book')]
        string $query = '',
        #[Schema(description: 'Only books by one of these authors', items: ['type' => 'string'])]
        array $authors = [],
        #[Schema(description: 'Only books of one of these series', items: ['type' => 'string'])]
        array $series = [],
        #[Schema(description: 'Only books with one of these tags', items: ['type' => 'string'])]
        array $tags = [],
        #[Schema(description: 'Reading status of the current user', items: ['type' => 'string', 'enum' => ['unread', 'read', 'favorite']])]
        array $status = [],
        #[Schema(minimum: 1)]
        int $page = 1,
        #[Schema(minimum: 1, maximum: 100)]
        int $perPage = 20,
    ): array {
        $user = $this->security->getUser();
        $criteria = new SearchCriteria($query, ['authors' => $authors, 'serie' => $series, 'tags' => $tags, 'status' => $status]);
        $this->searchHelper->prepareCriteria($criteria, max(1, min(100, $perPage)), max(1, $page), $user instanceof User ? $user->getId() : null)->execute();

        return [
            'found' => $this->searchHelper->getPagination()['total'],
            'page' => max(1, $page),
            'books' => array_values(array_map($this->bookView->brief(...), $this->searchHelper->getBooks())),
        ];
    }
}
