<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Author names a librarian marked as different people: the cleanup page no longer proposes to merge them.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'UNIQ_AUTHOR_DISMISSAL_KEY', columns: ['names_key'])]
class AuthorDuplicateDismissal
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64)]
    private string $namesKey;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $created;

    /**
     * @param list<string> $names
     */
    public function __construct(#[ORM\Column(type: Types::JSON)]
        private array $names)
    {
        $this->namesKey = self::key($this->names);
        $this->created = new \DateTimeImmutable();
    }

    /**
     * @param list<string> $names
     */
    public static function key(array $names): string
    {
        $keys = array_map(AuthorAlias::key(...), $names);
        sort($keys);

        return hash('sha256', implode("\n", array_unique($keys)));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * @return list<string>
     */
    public function getNames(): array
    {
        return $this->names;
    }

    public function getNamesKey(): string
    {
        return $this->namesKey;
    }

    public function getCreated(): \DateTimeImmutable
    {
        return $this->created;
    }
}
