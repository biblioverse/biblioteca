<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\MissingBookRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A book the library does not have, to find: a volume completing a series, or a standalone book (no series nor number).
 * It is not a Book: it has no file, and must not be synced, searched nor counted. It stays when the book is added, and is
 * only listed while the library does not have it (MissingBookRepository::findOpen(), StandaloneMissingBooks::findOpen()).
 */
#[ORM\Entity(repositoryClass: MissingBookRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_MISSING_BOOK_VOLUME', columns: ['serie', 'serie_index'])]
class MissingBook
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Written as in the books of the series; null for a standalone book */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $serie;

    #[ORM\Column(nullable: true)]
    private ?float $serieIndex;

    #[ORM\Column(length: 255)]
    private string $title;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $authors = [];

    /** ISBN-10 or ISBN-13, without hyphens */
    #[ORM\Column(length: 13, nullable: true)]
    private ?string $isbn = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $publisher = null;

    #[ORM\Column(nullable: true)]
    private ?int $year = null;

    /** What helps to find it: edition, source of the information… */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $note = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $created;

    public function __construct(string $title, ?string $serie = null, ?float $serieIndex = null)
    {
        $this->serie = $serie;
        $this->serieIndex = $serieIndex;
        $this->title = $title;
        $this->created = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSerie(): ?string
    {
        return $this->serie;
    }

    public function setSerie(string $serie): static
    {
        $this->serie = $serie;

        return $this;
    }

    public function getSerieIndex(): ?float
    {
        return $this->serieIndex;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getAuthors(): array
    {
        return $this->authors;
    }

    /**
     * @param list<string> $authors
     */
    public function setAuthors(array $authors): static
    {
        $this->authors = $authors;

        return $this;
    }

    public function getIsbn(): ?string
    {
        return $this->isbn;
    }

    public function setIsbn(?string $isbn): static
    {
        $this->isbn = $isbn;

        return $this;
    }

    public function getPublisher(): ?string
    {
        return $this->publisher;
    }

    public function setPublisher(?string $publisher): static
    {
        $this->publisher = $publisher;

        return $this;
    }

    public function getYear(): ?int
    {
        return $this->year;
    }

    public function setYear(?int $year): static
    {
        $this->year = $year;

        return $this;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): static
    {
        $this->note = $note;

        return $this;
    }

    public function getCreated(): \DateTimeImmutable
    {
        return $this->created;
    }
}
