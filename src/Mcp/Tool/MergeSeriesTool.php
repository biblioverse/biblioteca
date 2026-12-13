<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Metadata\BookListMerger;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\SecurityBundle\Security;

class MergeSeriesTool
{
    use LibraryWideChange;

    public function __construct(
        private readonly BookListMerger $merger,
        private readonly Security $security,
    ) {
    }

    /**
     * @param list<string> $series
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'merge_series',
        description: 'Merge the spellings of one series across the whole library: every book in one of "series" moves to "into" ("Discworld", "Disc World" and "Disc-world" into one name). Find the variants with list_series, and only merge series you are sure are the same: check their books with search_books when in doubt. The positions in the series are kept. Names are compared without case. This changes many books at once, verified ones included, and cannot be undone: call it with dryRun first to see which books it touches. Administrators only.',
    )]
    public function __invoke(
        #[Schema(description: 'The series names to replace', items: ['type' => 'string'], minItems: 1)]
        array $series,
        #[Schema(description: 'The series name to keep')]
        string $into,
        #[Schema(description: 'Only report the books that would change')]
        bool $dryRun = false,
    ): array {
        $this->requireAdmin($this->security);
        $into = trim((string) preg_replace('/\s+/u', ' ', $into));
        if ($into === '' || mb_strlen($into) > 100) {
            throw new ToolCallException('"into" must be a series name of 1 to 100 characters.');
        }
        $series = array_values(array_filter($series, is_string(...)));

        return ['into' => $into, 'merged' => $series] + $this->report($this->merger->mergeSeries($series, $into, $dryRun), $dryRun);
    }
}
