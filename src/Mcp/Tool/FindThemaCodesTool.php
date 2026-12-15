<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Metadata\Thema\ThemaScheme;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;

class FindThemaCodesTool
{
    public function __construct(private readonly ThemaScheme $scheme)
    {
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'find_thema_codes',
        description: 'Find Thema subject codes (the book trade classification) to classify books with set_thema. Search by words ("police procedural", "manga shonen", "France"), or browse the tree: without a query, "parent" lists the codes under a code (no parent: the top-level codes). Subject codes start with a letter (F fiction, X comics and manga…); qualifiers start with a digit (1 place, 3 period, 5 interest age). Read the notes: they say when to use a code.',
    )]
    public function __invoke(
        #[Schema(description: 'Words to search in the code headings')]
        string $query = '',
        #[Schema(description: 'Without a query: the code to list the children of')]
        ?string $parent = null,
        #[Schema(minimum: 1, maximum: 50)]
        int $limit = 20,
    ): array {
        if (!$this->scheme->isImported()) {
            throw new ToolCallException('The Thema codes are not imported in this library: an administrator must run thema:import.');
        }
        $parent = $parent === null || trim($parent) === '' ? null : strtoupper(trim($parent));
        $codes = trim($query) !== '' ? $this->scheme->search($query, 'en', $limit) : array_slice($this->scheme->children($parent), 0, 200);

        return ['codes' => array_map(fn (string $code): array => [
            'code' => $code,
            'heading' => $this->scheme->label($code),
            'path' => implode(' > ', array_map(fn (string $c): string => $this->scheme->label($c), $this->scheme->path($code))),
            'notes' => $this->scheme->get($code)['notes'] ?? '',
            'has_children' => $this->scheme->children($code) !== [],
        ], $codes)];
    }
}
