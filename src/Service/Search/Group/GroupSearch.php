<?php

namespace App\Service\Search\Group;

use App\Entity\BookInteraction;
use App\Entity\User;
use App\Enum\ReadStatus;
use App\Metadata\Groups\BookGroups;
use App\Service\Search\SearchHelper;
use Biblioverse\TypesenseBundle\Client\ClientInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Finds the authors and series matching a text query, in a single Typesense request.
 *
 * @phpstan-type GroupHit array{type: string, field: string, name: string, nameHtml: string, bookCount: int, booksFinished: ?int, related: list<string>, cover: string}
 */
class GroupSearch
{
    private const string HIGHLIGHT_START = "\u{E000}";
    private const string HIGHLIGHT_END = "\u{E001}";

    public function __construct(
        private readonly ClientInterface $client,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly BookGroups $bookGroups,
    ) {
    }

    /**
     * @return array<string, list<GroupHit>> hits per group type ("authors", "series"); empty when nothing matches
     */
    public function search(string $query, int $limit = 3, ?User $user = null): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2 || !SearchHelper::isTextQuery($query)) {
            return [];
        }

        $types = GroupType::cases();
        // A reader limited to some tags only gets the authors and series of the books they may see
        $limited = $user instanceof User && $user->isLimited();
        try {
            $response = $this->client->getMultiSearch()->perform(
                ['searches' => array_map(static fn (GroupType $type) => ['collection' => $type->collectionName()], $types)],
                [
                    'q' => $query,
                    // A match in the name counts far more than in the related series/authors
                    'query_by' => 'name,related',
                    'query_by_weights' => '10,1',
                    'infix' => 'fallback,off',
                    'num_typos' => 2,
                    // Every word must match: "stephen king" must not return every Stephen
                    'drop_tokens_threshold' => 0,
                    'prioritize_exact_match' => true,
                    'text_match_type' => 'max_weight',
                    'sort_by' => '_text_match:desc,book_count:desc',
                    'per_page' => $limited ? $limit * 5 : $limit,
                    'highlight_fields' => 'name',
                    'highlight_start_tag' => self::HIGHLIGHT_START,
                    'highlight_end_tag' => self::HIGHLIGHT_END,
                ],
            );
        } catch (\Throwable $e) {
            // e.g. collections not populated yet: books are still searchable
            $this->logger->warning('Authors/series search failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            return [];
        }

        $result = [];
        foreach ($types as $index => $type) {
            $hits = $this->parseHits($type, $response['results'][$index] ?? null);
            if ($limited) {
                $hits = array_slice($this->visibleOnly($type, $hits, $user), 0, $limit);
            }
            if ($hits !== []) {
                $result[$type->value] = $user instanceof User ? $this->addReadCounts($type, $hits, $user) : $hits;
            }
        }

        return $result;
    }

    /**
     * @param list<GroupHit> $hits
     *
     * @return list<GroupHit>
     */
    private function visibleOnly(GroupType $type, array $hits, User $user): array
    {
        $this->bookGroups->forReader($user);
        $visible = [];
        foreach ($hits as $hit) {
            $group = $this->bookGroups->get($type === GroupType::Series ? BookGroups::SERIES : BookGroups::AUTHORS, $hit['name']);
            if ($group !== null) {
                $visible[] = ['bookCount' => $group['count'], 'cover' => $group['covers'][0] ?? ''] + $hit;
            }
        }

        return $visible;
    }

    /**
     * @return list<GroupHit>
     */
    private function parseHits(GroupType $type, mixed $result): array
    {
        if (!is_array($result) || !is_array($result['hits'] ?? null)) {
            if (is_array($result) && isset($result['error'])) {
                $this->logger->warning('Authors/series search failed: {message}', ['message' => json_encode($result['error'])]);
            }

            return [];
        }

        $hits = [];
        foreach ($result['hits'] as $hit) {
            $document = is_array($hit) ? ($hit['document'] ?? null) : null;
            if (!is_array($document) || !is_string($document['name'] ?? null)) {
                continue;
            }
            $nameHtml = htmlspecialchars($document['name'], ENT_QUOTES);
            foreach (is_array($hit['highlights'] ?? null) ? $hit['highlights'] : [] as $highlight) {
                if (is_array($highlight) && ($highlight['field'] ?? null) === 'name' && is_string($highlight['snippet'] ?? null)) {
                    $nameHtml = SearchHelper::snippetToHtml($highlight['snippet']);
                }
            }
            $related = is_array($document['related'] ?? null) ? array_values(array_filter($document['related'], is_string(...))) : [];

            $hits[] = [
                'type' => $type->value,
                'field' => $type->bookField(),
                'name' => $document['name'],
                'nameHtml' => $nameHtml,
                'bookCount' => is_int($document['book_count'] ?? null) ? $document['book_count'] : 0,
                'booksFinished' => null,
                'related' => $related,
                'cover' => is_string($document['cover'] ?? null) ? $document['cover'] : '',
            ];
        }

        return $hits;
    }

    /**
     * @param list<GroupHit> $hits
     *
     * @return list<GroupHit>
     */
    private function addReadCounts(GroupType $type, array $hits, User $user): array
    {
        foreach ($hits as $i => $hit) {
            $qb = $this->entityManager->createQueryBuilder()
                ->select('COUNT(DISTINCT book.id)')
                ->from(BookInteraction::class, 'interaction')
                ->join('interaction.book', 'book')
                ->where('interaction.user = :user')
                ->andWhere('interaction.readStatus = :finished')
                ->setParameter('user', $user)
                ->setParameter('finished', ReadStatus::Finished);
            if ($type === GroupType::Series) {
                $qb->andWhere('book.serie = :name')->setParameter('name', $hit['name']);
            } else {
                $qb->andWhere('JSON_CONTAINS(book.authors, :name) = 1')->setParameter('name', json_encode($hit['name'], JSON_THROW_ON_ERROR));
            }
            $hits[$i]['booksFinished'] = (int) $qb->getQuery()->getSingleScalarResult();
        }

        return $hits;
    }
}
