<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A code of the Thema subject classification (EDItEUR), imported from the official files by thema:import.
 * Subject codes start with a letter (F: fiction, X: comics…), qualifiers with a digit (1: place, 3: time, 5: age…).
 */
#[ORM\Entity]
#[ORM\Index(name: 'IDX_THEMA_PARENT', columns: ['parent'])]
class ThemaCode
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 16)]
        private string $code,
        #[ORM\Column(length: 16, nullable: true)]
        private ?string $parent,
        #[ORM\Column(type: Types::TEXT)]
        private string $labelEn,
        #[ORM\Column(type: Types::TEXT)]
        private string $labelFr,
        #[ORM\Column(type: Types::TEXT)]
        private string $notesEn = '',
    ) {
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getParent(): ?string
    {
        return $this->parent;
    }

    public function getLabelEn(): string
    {
        return $this->labelEn;
    }

    public function getLabelFr(): string
    {
        return $this->labelFr;
    }

    public function getNotesEn(): string
    {
        return $this->notesEn;
    }

    public function update(?string $parent, string $labelEn, string $labelFr, string $notesEn): void
    {
        $this->parent = $parent;
        $this->labelEn = $labelEn;
        $this->labelFr = $labelFr;
        $this->notesEn = $notesEn;
    }
}
