<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\Tag;
use App\Entity\TagKind;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * The authors, series, tags and publishers of the library with their book counts (BookRepository::getAll*()): reading
 * them goes through every book, for the home page, the group pages, the search palette, OPDS and MCP. They are kept
 * per reader (the books they may see and the ones they finished) until a book changes one of them, or the reader's
 * interactions or allowed tags change. The tree and the kinds of the tags decide which books a limited reader may see
 * (BookAccess): changing them clears everything too.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
class BookGroupsCache
{
    private const string ALL = 'book_groups';
    /** What the counts are made of, and which readers may see the book */
    private const array BOOK_FIELDS = ['authors', 'serie', 'serieIndex', 'tags', 'publisher', 'library'];
    private const array INTERACTION_FIELDS = ['readStatus', 'readingList'];
    /** Which books the reader may see */
    private const array USER_FIELDS = ['allowedTags', 'allowedWithoutKind', 'allowedLibraries'];
    private const array TAG_FIELDS = ['name', 'nameKey', 'kind', 'parent'];

    /** @var array<string, true> cache tags to invalidate after the flush */
    private array $pending = [];

    public function __construct(
        #[Autowire(service: 'book_groups.cache')]
        private readonly TagAwareCacheInterface $cache,
    ) {
    }

    /**
     * @template T of array
     *
     * @param callable(): T $compute
     *
     * @return T
     */
    public function get(string $group, ?int $userId, callable $compute): array
    {
        return $this->cache->get(sprintf('%s.%s.%d', self::ALL, $group, $userId ?? 0), static function (ItemInterface $item) use ($compute, $userId): array {
            $item->tag([self::ALL, self::userTag($userId)]);

            return $compute();
        });
    }

    public function clear(): void
    {
        $this->cache->invalidateTags([self::ALL]);
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();
        foreach ([...$unitOfWork->getScheduledEntityInsertions(), ...$unitOfWork->getScheduledEntityDeletions()] as $entity) {
            $this->changed($entity);
        }
        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            $fields = match (true) {
                $entity instanceof Book => self::BOOK_FIELDS,
                $entity instanceof BookInteraction => self::INTERACTION_FIELDS,
                $entity instanceof User => self::USER_FIELDS,
                $entity instanceof Tag => self::TAG_FIELDS,
                default => [],
            };
            if ($fields !== [] && array_intersect_key($unitOfWork->getEntityChangeSet($entity), array_flip($fields)) !== []) {
                $this->changed($entity);
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if ($this->pending !== []) {
            $tags = array_keys($this->pending);
            $this->pending = [];
            $this->cache->invalidateTags($tags);
        }
    }

    private function changed(object $entity): void
    {
        if ($entity instanceof Book || $entity instanceof Tag || $entity instanceof TagKind) {
            $this->pending[self::ALL] = true;
        } elseif ($entity instanceof BookInteraction) {
            $this->pending[self::userTag($entity->getUser()->getId())] = true;
        } elseif ($entity instanceof User && $entity->getId() !== null) {
            $this->pending[self::userTag($entity->getId())] = true;
        }
    }

    private static function userTag(?int $userId): string
    {
        return sprintf('%s.user%d', self::ALL, $userId ?? 0);
    }
}
