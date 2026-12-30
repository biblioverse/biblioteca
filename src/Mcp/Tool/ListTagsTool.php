<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Entity\Tag;
use App\Mcp\ReadableBooks;
use App\Metadata\Tags\TagCatalog;
use App\Repository\BookRepository;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;

class ListTagsTool
{
    public function __construct(private readonly BookRepository $bookRepository, private readonly TagCatalog $catalog, private readonly ReadableBooks $readableBooks)
    {
    }

    /**
     * @return list<array{tag: string, books: int, kind: ?string, parent: ?string, is_parent: bool, use_subtags: bool}>
     */
    #[McpTool(
        name: 'list_tags',
        description: 'The tags of the library, most used first, with their kind (see list_tag_kinds) and parent tag. A tag with sub-tags is a parent ("is_parent"); when its kind wants sub-tags only ("use_subtags"), never give it to books: give one of its sub-tags. Reuse these tags, with the same spelling, when tagging books. To clean them up, see merge_tags, remove_tags and organize_tags.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function __invoke(
        #[Schema(minimum: 1, maximum: 5000)]
        int $limit = 200,
        #[Schema(description: 'Only the tags of this kind; "none" for the tags without kind')]
        string $kind = '',
        #[Schema(description: 'Only the tags whose name contains this text, case ignored')]
        string $contains = '',
    ): array {
        $contains = mb_strtolower(trim($contains));
        /** @var array<int|string, array{tag: string, books: int}> $tags numeric tags become int keys */
        $tags = [];
        foreach ($this->bookRepository->getAllTags() as $item) {
            if ($item['item'] === null || trim($item['item']) === '') {
                continue;
            }
            $key = Tag::key($item['item']);
            $tags[$key] = ['tag' => $tags[$key]['tag'] ?? $item['item'], 'books' => ($tags[$key]['books'] ?? 0) + $item['bookCount']];
        }
        // Tags known to the library but not on books yet (parents, mostly)
        foreach ($this->readableBooks->catalogTags(array_column($tags, 'tag')) as $key => $entry) {
            $tags[$key] ??= ['tag' => $entry['name'], 'books' => 0];
        }
        $result = [];
        foreach ($tags as $tag) {
            if ($contains !== '' && !str_contains(mb_strtolower($tag['tag']), $contains)) {
                continue;
            }
            $kindOf = $this->catalog->kind($this->catalog->kindOf($tag['tag']));
            if ($kind !== '' && ($kind === 'none' ? $kindOf !== null : mb_strtolower($kindOf['name'] ?? '') !== mb_strtolower($kind))) {
                continue;
            }
            $ancestors = $this->catalog->ancestors($tag['tag']);
            $result[] = $tag + ['kind' => $kindOf['name'] ?? null, 'parent' => $ancestors === [] ? null : end($ancestors), 'is_parent' => $this->catalog->isParent($tag['tag']), 'use_subtags' => $this->catalog->mustUseSubtag($tag['tag'])];
        }
        usort($result, static fn (array $a, array $b): int => $b['books'] <=> $a['books']);

        return array_slice($result, 0, max(1, min(5000, $limit)));
    }
}
