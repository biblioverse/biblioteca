<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Metadata\BookListMerger;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\SecurityBundle\Security;

class MergeTagsTool
{
    use LibraryWideChange;

    public function __construct(
        private readonly BookListMerger $merger,
        private readonly Security $security,
    ) {
    }

    /**
     * @param list<string> $tags
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'merge_tags',
        description: 'Merge tags into one across the whole library: every book tagged with one of "tags" gets "into" instead. Use it for synonyms, translations, typos and singular/plural variants found with list_tags, or to rename a tag (one tag in "tags"). Tags are compared without case. This changes many books at once, verified ones included, and cannot be undone: call it with dryRun first to see which books it touches. Administrators only.',
    )]
    public function __invoke(
        #[Schema(description: 'The tags to replace', items: ['type' => 'string'], minItems: 1)]
        array $tags,
        #[Schema(description: 'The tag to keep, spelled as it should be')]
        string $into,
        #[Schema(description: 'Only report the books that would change')]
        bool $dryRun = false,
    ): array {
        $this->requireAdmin($this->security);
        $into = trim((string) preg_replace('/\s+/u', ' ', $into));
        if ($into === '' || mb_strlen($into) > 40) {
            throw new ToolCallException('"into" must be a tag of 1 to 40 characters. To delete tags, use remove_tags.');
        }
        $tags = array_values(array_filter($tags, is_string(...)));

        return ['into' => $into, 'merged' => $tags] + $this->report($this->merger->mergeTags($tags, $into, $dryRun), $dryRun);
    }
}
