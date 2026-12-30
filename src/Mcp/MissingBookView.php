<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Entity\MissingBook;

/**
 * How the books to find are shown to MCP clients.
 */
final class MissingBookView
{
    /**
     * @return array{id: ?int, serie: ?string, serie_index: ?float, title: string, authors: list<string>, isbn: ?string, publisher: ?string, year: ?int, note: ?string}
     */
    public static function of(MissingBook $missing): array
    {
        return [
            'id' => $missing->getId(),
            'serie' => $missing->getSerie(),
            'serie_index' => $missing->getSerieIndex(),
            'title' => $missing->getTitle(),
            'authors' => $missing->getAuthors(),
            'isbn' => $missing->getIsbn(),
            'publisher' => $missing->getPublisher(),
            'year' => $missing->getYear(),
            'note' => $missing->getNote(),
        ];
    }
}
