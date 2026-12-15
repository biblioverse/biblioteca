<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Thema codes given to the books of a tag: applied to the books that have the tag, and to the ones that get it later.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'UNIQ_THEMA_TAG_KEY', columns: ['tag_key'])]
class ThemaTagMapping
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private string $tagKey;

    /**
     * @param list<string> $codes
     */
    public function __construct(
        #[ORM\Column(length: 255)]
        private string $tag,
        #[ORM\Column(type: Types::JSON)]
        private array $codes,
        #[ORM\Column]
        private bool $removeTag = false,
    ) {
        $this->tagKey = self::key($tag);
    }

    public static function key(string $tag): string
    {
        return mb_strtolower(trim($tag));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTag(): string
    {
        return $this->tag;
    }

    public function getTagKey(): string
    {
        return $this->tagKey;
    }

    /**
     * @return list<string>
     */
    public function getCodes(): array
    {
        return $this->codes;
    }

    /**
     * @param list<string> $codes
     */
    public function setCodes(array $codes): void
    {
        $this->codes = $codes;
    }

    public function isRemoveTag(): bool
    {
        return $this->removeTag;
    }

    public function setRemoveTag(bool $removeTag): void
    {
        $this->removeTag = $removeTag;
    }
}
