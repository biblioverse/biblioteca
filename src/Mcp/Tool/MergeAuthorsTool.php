<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Metadata\BookListMerger;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\SecurityBundle\Security;

class MergeAuthorsTool
{
    use LibraryWideChange;

    public function __construct(
        private readonly BookListMerger $merger,
        private readonly Security $security,
    ) {
    }

    /**
     * @param list<string> $authors
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'merge_authors',
        description: 'Merge the spellings of one author across the whole library: every book by one of "authors" gets "into" instead ("Tolkien", "J R R Tolkien", "Tolkien, J.R.R." into "J.R.R. Tolkien"). Find the variants with list_authors, and only merge names you are sure are the same person: check their books with search_books when in doubt. Names are compared without case. This changes many books at once, verified ones included, and cannot be undone: call it with dryRun first to see which books it touches. Administrators only.',
    )]
    public function __invoke(
        #[Schema(description: 'The spellings to replace', items: ['type' => 'string'], minItems: 1)]
        array $authors,
        #[Schema(description: 'The full name to keep, "Firstname Lastname"')]
        string $into,
        #[Schema(description: 'Only report the books that would change')]
        bool $dryRun = false,
    ): array {
        $this->requireAdmin($this->security);
        $into = trim((string) preg_replace('/\s+/u', ' ', $into));
        if ($into === '' || mb_strlen($into) > 100) {
            throw new ToolCallException('"into" must be an author name of 1 to 100 characters.');
        }
        $authors = array_values(array_filter($authors, is_string(...)));

        return ['into' => $into, 'merged' => $authors] + $this->report($this->merger->mergeAuthors($authors, $into, $dryRun), $dryRun);
    }
}
