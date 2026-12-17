<?php

namespace App\Service\Search\Group;

use Biblioverse\TypesenseBundle\Client\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Re-computes some authors/series documents after their books changed.
 */
class GroupIndexer
{
    public function __construct(
        private readonly GroupAggregator $aggregator,
        private readonly ClientInterface $client,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<string> $names
     */
    public function reindex(GroupType $type, array $names): void
    {
        $names = array_values(array_unique(array_filter(array_map(trim(...), $names), static fn (string $n) => $n !== '')));
        if ($names === []) {
            return;
        }

        try {
            $documents = $this->aggregator->aggregate($type, $names);
            $documentsApi = $this->client->getCollection($type->collectionName())->documents;
            if ($documents !== []) {
                $documentsApi->import(array_values($documents), ['action' => 'upsert']);
            }

            // Groups without books anymore
            $removed = array_map($type->documentId(...), array_values(array_diff($names, array_keys($documents))));
            if ($removed !== []) {
                $documentsApi->delete(['filter_by' => 'id:['.implode(',', $removed).']']);
            }
        } catch (\Throwable $e) {
            // The search index must never prevent saving books; the next populate fixes it
            $this->logger->warning('Could not update the {type} search index: {message}', ['type' => $type->value, 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }
}
