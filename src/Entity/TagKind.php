<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A kind of tag (genre, place, audience…): a book should have a tag of each required kind, and at most one of a single kind.
 */
#[ORM\Entity]
class TagKind
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 60)]
    private string $name;

    public function __construct(string $name, /** Every book should have a tag of this kind */
        #[ORM\Column]
        private bool $required = false, /** A book should have at most one tag of this kind */
        #[ORM\Column]
        private bool $single = false, #[ORM\Column]
        private int $position = 0)
    {
        $this->setName($name);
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
        $this->name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, 60);

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): static
    {
        $this->position = $position;

        return $this;
    }

    public function isRequired(): bool
    {
        return $this->required;
    }

    public function setRequired(bool $required): static
    {
        $this->required = $required;

        return $this;
    }

    public function isSingle(): bool
    {
        return $this->single;
    }

    public function setSingle(bool $single): static
    {
        $this->single = $single;

        return $this;
    }
}
