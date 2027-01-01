<?php

declare(strict_types=1);

namespace App\Service\Home;

use App\Service\Search\SearchCriteria;
use App\Service\Search\SearchHelper;
use Psr\Log\LoggerInterface;

/**
 * For the librarians' card of the home page: how many books need work, by kind of work, as the
 * views of the page the card links to (LibrarianBookController). Counted in the search index, faster than that page.
 */
class LibraryHealth
{
    public function __construct(
        private readonly SearchHelper $searchHelper,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{books: int, issues: array<string, int>}|null books per view of the page (BookWorklist::VIEWS), null when the index cannot tell
     */
    public function summary(): ?array
    {
        $criteria = new SearchCriteria();
        try {
            $search = $this->searchHelper->prepareCriteria($criteria, 1, excludeHidden: false)->execute();
        } catch (\Throwable $e) {
            $this->logger->warning('Could not count the books needing work: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            return null;
        }

        $byField = [];
        foreach ($search->getFacets() as $facet) {
            if (!is_array($facet) || !is_string($facet['field_name'] ?? null) || !is_array($facet['counts'] ?? null)) {
                continue;
            }
            $byField[$facet['field_name']] = [];
            foreach ($facet['counts'] as $count) {
                if (is_array($count) && is_scalar($count['value'] ?? null) && is_int($count['count'] ?? null)) {
                    $byField[$facet['field_name']][(string) $count['value']] = $count['count'];
                }
            }
        }
        // An index older than these fields: the search ran without them
        if (!isset($byField['tag_marks'], $byField['verified'])) {
            return null;
        }
        $issues = [
            'not_verified' => $byField['verified']['false'] ?? 0,
            'missing_summary' => $byField['summary_empty']['true'] ?? 0,
            'missing_tags' => $byField['tags_empty']['true'] ?? 0,
            'tags_parent' => $byField['tag_marks']['parent'] ?? 0,
            'tags_missing' => $byField['tag_marks']['missing'] ?? 0,
            'tags_several' => $byField['tag_marks']['several'] ?? 0,
            'tags_unsorted' => $byField['tag_marks']['unsorted'] ?? 0,
        ];

        return ['books' => (int) $search->getPagination()['total'], 'issues' => $issues];
    }
}
