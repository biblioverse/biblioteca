<?php

namespace App\Mcp\Tool;

use App\Metadata\Thema\ThemaScheme;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

class GetThemaOutlineTool
{
    private const int MAX_LINES = 600;

    public function __construct(private readonly ThemaScheme $scheme)
    {
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'get_thema_outline',
        description: 'The Thema classification as an indented outline, one "CODE heading" per line: without "branch", the top of the whole tree; with a branch (e.g. "F" fiction, "X" comics and manga, "FF" crime fiction, "1" places, "5A" interest ages), the codes under it. Read the fiction (F) and comics (X) branches before classifying a library of novels and comics; go deeper with a branch or find_thema_codes.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function __invoke(
        #[Schema(description: 'The code to start from; empty for the whole tree')]
        string $branch = '',
        #[Schema(description: 'How many levels to show under the branch', minimum: 1, maximum: 4)]
        int $depth = 2,
    ): array {
        if (!$this->scheme->isImported()) {
            throw new ToolCallException('The Thema codes are not imported in this library: an administrator must run thema:import.');
        }
        $branch = strtoupper(trim($branch));
        if ($branch !== '' && !$this->scheme->has($branch)) {
            throw new ToolCallException(sprintf('Unknown Thema code "%s".', $branch));
        }
        $depth = max(1, min(4, $depth));

        $lines = [];
        $truncated = false;
        $walk = function (?string $code, int $level) use (&$walk, &$lines, &$truncated, $depth): void {
            foreach ($this->scheme->children($code) as $child) {
                if (count($lines) >= self::MAX_LINES) {
                    $truncated = true;

                    return;
                }
                $more = $level === $depth && $this->scheme->children($child) !== [] ? ' […]' : '';
                $lines[] = str_repeat('  ', $level - 1).$child.' '.$this->scheme->label($child).$more;
                if ($level < $depth) {
                    $walk($child, $level + 1);
                }
            }
        };
        $walk($branch === '' ? null : $branch, 1);

        return [
            'branch' => $branch === '' ? null : $branch.' '.$this->scheme->label($branch),
            'outline' => implode("\n", $lines),
            'note' => ($truncated ? 'Cut at '.self::MAX_LINES.' lines: ask for a narrower branch. ' : '').'"[…]" marks codes with more levels below.',
        ];
    }
}
