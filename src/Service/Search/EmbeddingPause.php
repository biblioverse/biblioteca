<?php

declare(strict_types=1);

namespace App\Service\Search;

use App\Config\ConfigValue;
use App\Entity\Book;
use Biblioverse\TypesenseBundle\Client\ClientInterface;
use Biblioverse\TypesenseBundle\Mapper\Locator\MapperLocatorInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Embeddings paused by an administrator, for a lot of work on books: the books are still indexed at every change, but
 * their embedding (semantic search, similar books) is not computed again (BookBulkIndexer leaves the embedding source
 * out); a full populate computes them at the end. Admins see a warning on every page while paused, then until the next
 * populate.
 */
class EmbeddingPause implements ResetInterface
{
    private const string PAUSED = 'SEARCH_EMBEDDINGS_PAUSED';
    /** Set when paused, cleared by a successful populate: embeddings miss the changes made meanwhile */
    private const string STALE = 'SEARCH_EMBEDDINGS_STALE';
    public const string POPULATE_COMMAND = 'biblioverse:typesense:populate';
    public const string EMBEDDING_SOURCE = 'embedding_source';

    /** @var array<string, bool> */
    private array $values = [];

    private ?bool $indexKeepsEmbeddings = null;

    public function __construct(
        private readonly ConfigValue $config,
        private readonly ClientInterface $client,
        private readonly MapperLocatorInterface $mappers,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Whether the search index computes the embeddings from the embedding source only, so leaving it out keeps them.
     * An index created before the embedding source existed computes them from the tags and the summary: every change
     * of the books computes them again, paused or not, until a populate creates the index again.
     */
    public function indexKeepsEmbeddings(): bool
    {
        if ($this->indexKeepsEmbeddings === null) {
            $this->indexKeepsEmbeddings = true;
            foreach (array_keys($this->mappers->getEntityTransformers(Book::class)) as $collection) {
                try {
                    $schema = $this->client->getCollection($collection)->retrieve();
                } catch (\Throwable $e) {
                    // Unreachable index: nothing to say about it here
                    $this->logger->warning('Could not read the search index schema: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
                    continue;
                }
                foreach ((array) ($schema['fields'] ?? []) as $field) {
                    if (is_array($field) && is_array($field['embed'] ?? null) && ($field['embed']['from'] ?? null) !== [self::EMBEDDING_SOURCE]) {
                        $this->indexKeepsEmbeddings = false;
                    }
                }
            }
        }

        return $this->indexKeepsEmbeddings;
    }

    public function isPaused(): bool
    {
        return $this->flag(self::PAUSED);
    }

    /**
     * Embeddings miss changes: paused, or resumed but not populated since.
     */
    public function isStale(): bool
    {
        return $this->flag(self::STALE);
    }

    public function pause(): void
    {
        $this->set(self::PAUSED, true);
        $this->set(self::STALE, true);
    }

    public function resume(): void
    {
        $this->set(self::PAUSED, false);
    }

    /**
     * A full populate computed every embedding again.
     */
    #[AsEventListener(event: ConsoleEvents::TERMINATE)]
    public function onCommandEnd(ConsoleTerminateEvent $event): void
    {
        if ($event->getExitCode() === 0 && $event->getCommand()?->getName() === self::POPULATE_COMMAND && !$this->isPaused()) {
            $this->populated();
        }
    }

    /**
     * Every embedding was computed again.
     */
    public function populated(): void
    {
        $this->set(self::STALE, false);
    }

    public function reset(): void
    {
        $this->values = [];
        $this->indexKeepsEmbeddings = null;
    }

    private function flag(string $name): bool
    {
        return $this->values[$name] ??= $this->config->resolve($name) === '1';
    }

    private function set(string $name, bool $value): void
    {
        $this->config->update($name, $value ? '1' : null);
        $this->values[$name] = $value;
    }
}
