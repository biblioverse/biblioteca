<?php

declare(strict_types=1);

namespace App\Service;

use App\Service\Search\SearchCriteria;

class FilteredBookUrlGenerator
{
    /**
     * Query-string parameters of the search page filtered on the given facet values, e.g. ['tags' => ['Fantasy']].
     */
    public function getParametersArray(array $values): array
    {
        return (new SearchCriteria('', $values))->toUrlParameters();
    }
}
