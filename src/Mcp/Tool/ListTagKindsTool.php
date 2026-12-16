<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Metadata\Tags\TagCatalog;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;

class ListTagKindsTool
{
    public function __construct(private readonly TagCatalog $catalog)
    {
    }

    /**
     * @return list<array{kind: string, required: bool, single: bool, subtags_only: bool, tags: int}>
     */
    #[McpTool(
        name: 'list_tag_kinds',
        description: 'The kinds of tags of the library (genre, place, audience…) and their rules: "required" kinds need a tag on every book, "single" kinds at most one per book, and "subtags_only" kinds want their most precise tags on books (never a tag that has sub-tags). Follow them when tagging books.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function __invoke(): array
    {
        $counts = [];
        foreach ($this->catalog->all() as $entry) {
            if ($entry['kind'] !== null) {
                $counts[$entry['kind']] = ($counts[$entry['kind']] ?? 0) + 1;
            }
        }

        return array_values(array_map(static fn (array $kind): array => ['kind' => $kind['name'], 'required' => $kind['required'], 'single' => $kind['single'], 'subtags_only' => $kind['leafOnly'], 'tags' => $counts[$kind['id']] ?? 0], $this->catalog->kinds()));
    }
}
