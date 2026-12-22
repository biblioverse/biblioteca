<?php

namespace App\Entity;

use App\Repository\AuthorAliasRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A spelling of an author that the library replaces with another one ("Tolkien, J.R.R." → "J.R.R. Tolkien"),
 * remembered when authors are merged or renamed so that new books with the old spelling get the kept one.
 */
#[ORM\Entity(repositoryClass: AuthorAliasRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_AUTHOR_ALIAS_KEY', columns: ['alias_key'])]
class AuthorAlias
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** The spelling as it was written */
    #[ORM\Column(length: 255)]
    private string $alias;

    /** The spelling compared: lower case, trimmed */
    #[ORM\Column(length: 255)]
    private string $aliasKey;

    #[ORM\Column(length: 255)]
    private string $canonical;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $created;

    public function __construct(string $alias, string $canonical)
    {
        $this->alias = trim($alias);
        $this->aliasKey = self::key($alias);
        $this->canonical = trim($canonical);
        $this->created = new \DateTimeImmutable();
    }

    public static function key(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAlias(): string
    {
        return $this->alias;
    }

    public function getAliasKey(): string
    {
        return $this->aliasKey;
    }

    public function getCanonical(): string
    {
        return $this->canonical;
    }

    public function setCanonical(string $canonical): void
    {
        $this->canonical = trim($canonical);
    }

    public function getCreated(): \DateTimeImmutable
    {
        return $this->created;
    }
}
