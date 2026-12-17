<?php

declare(strict_types=1);

namespace App\Service\Search;

use App\Config\ConfigValue;
use Biblioverse\TypesenseBundle\EventSubscriber\IndexCollectionSubscriber;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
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

    /** @var array<string, bool> */
    private array $values = [];

    public function __construct(
        private readonly ConfigValue $config,
        private readonly IndexCollectionSubscriber $autoIndex,
        #[Autowire(param: 'biblioverse_typesense.config.auto_update')]
        private readonly bool $autoUpdate,
    ) {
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
        $this->autoIndex->setEnabled(false);
    }

    public function resume(): void
    {
        $this->set(self::PAUSED, false);
        $this->autoIndex->setEnabled($this->autoUpdate);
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
