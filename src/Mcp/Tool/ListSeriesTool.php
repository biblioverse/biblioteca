<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Repository\BookRepository;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;

class ListSeriesTool
{
    public function __construct(private readonly BookRepository $bookRepository)
    {
    }

    /**
     * @return list<array{serie: string, books: int}>
     */
    #[McpTool(
        name: 'list_series',
        description: 'The series of the library with their number of books, sorted by name so that spellings of the same series are easy to spot. Merge them with merge_series.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function __invoke(
        #[Schema(description: 'Only series whose name contains this text')]
        string $contains = '',
        #[Schema(minimum: 1, maximum: 5000)]
        int $limit = 1000,
    ): array {
        $contains = mb_strtolower(trim($contains));
        $series = array_values(array_filter(
            $this->bookRepository->getAllSeries(),
            static fn (array $a) => (string) $a['item'] !== '' && ($contains === '' || str_contains(mb_strtolower((string) $a['item']), $contains)),
        ));
        usort($series, static fn (array $a, array $b) => strnatcasecmp((string) $a['item'], (string) $b['item']));

        return array_map(
            static fn (array $a) => ['serie' => (string) $a['item'], 'books' => $a['bookCount']],
            array_slice($series, 0, max(1, min(5000, $limit))),
        );
    }
}
