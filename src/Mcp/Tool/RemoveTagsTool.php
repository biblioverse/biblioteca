<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Metadata\BookListMerger;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Symfony\Bundle\SecurityBundle\Security;

class RemoveTagsTool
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
        name: 'remove_tags',
        description: 'Remove tags from every book of the library: meaningless tags ("General", "Ebook", "Fiction - General"), store categories, or tags that are an author, a title or a series. Tags are compared without case. This changes many books at once, verified ones included, and cannot be undone: call it with dryRun first to see which books it touches. Administrators only.',
    )]
    public function __invoke(
        #[Schema(description: 'The tags to remove', items: ['type' => 'string'], minItems: 1)]
        array $tags,
        #[Schema(description: 'Only report the books that would change')]
        bool $dryRun = false,
    ): array {
        $this->requireAdmin($this->security);
        $tags = array_values(array_filter($tags, is_string(...)));

        return ['removed' => $tags] + $this->report($this->merger->mergeTags($tags, null, $dryRun), $dryRun);
    }
}
