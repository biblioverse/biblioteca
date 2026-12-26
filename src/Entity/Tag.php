<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * What the library knows about a tag used on books (books keep their tags as strings): its kind and the tag it is nested under.
 * A tag with sub-tags is a parent: books should get one of its sub-tags, not the parent itself.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'UNIQ_TAG_NAME_KEY', columns: ['name_key'])]
class Tag
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Spelled as on the books (see Book::normalizeTag()) */
    #[ORM\Column(length: 255)]
    private string $name;

    /** The name compared: lower case */
    #[ORM\Column(length: 255)]
    private string $nameKey;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Tag $parent = null;

    public function __construct(string $name, #[ORM\ManyToOne]
        #[ORM\JoinColumn(onDelete: 'SET NULL')]
        private ?TagKind $kind = null)
    {
        $this->setName($name);
    }

    public static function key(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = Book::normalizeTag($name);
        $this->nameKey = self::key($this->name);

        return $this;
    }

    public function getNameKey(): string
    {
        return $this->nameKey;
    }

    public function getKind(): ?TagKind
    {
        return $this->kind;
    }

    public function setKind(?TagKind $kind): static
    {
        $this->kind = $kind;

        return $this;
    }

    public function getParent(): ?Tag
    {
        return $this->parent;
    }

    public function setParent(?Tag $parent): static
    {
        $this->parent = $parent;

        return $this;
    }
}
