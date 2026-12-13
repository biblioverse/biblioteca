<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Repository\BookRepository;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;

class ListTagsTool
{
    public function __construct(private readonly BookRepository $bookRepository)
    {
    }

    /**
     * @return list<array{tag: string, books: int}>
     */
    #[McpTool(
        name: 'list_tags',
        description: 'The tags used in the library, most used first. Reuse them, with the same spelling, when tagging books. To clean them up, see merge_tags and remove_tags.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function __invoke(
        #[Schema(minimum: 1, maximum: 5000)]
        int $limit = 200,
    ): array {
        $tags = $this->bookRepository->getAllTags();
        usort($tags, static fn (array $a, array $b) => $b['bookCount'] <=> $a['bookCount']);

        return array_map(
            static fn (array $t) => ['tag' => (string) $t['item'], 'books' => $t['bookCount']],
            array_slice(array_values(array_filter($tags, static fn (array $t) => (string) $t['item'] !== '')), 0, max(1, min(5000, $limit))),
        );
    }
}
