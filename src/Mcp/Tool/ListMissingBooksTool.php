<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Mcp\MissingBookView;
use App\Metadata\Series\SeriesHealth;
use App\Repository\MissingBookRepository;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Symfony\Bundle\SecurityBundle\Security;

class ListMissingBooksTool
{
    use LibraryWideChange;

    /** A magazine numbered by year would list two thousand numbers */
    private const int LISTED_NUMBERS = 50;

    public function __construct(
        private readonly MissingBookRepository $missingBooks,
        private readonly SeriesHealth $seriesHealth,
        private readonly Security $security,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'list_missing_books',
        description: 'The volumes the user has to find to complete the series of the library. "missing_books" are those already recorded with add_missing_books; they leave the list once the library has a book with this series and position. "gaps" are the numbers missing between the volumes of a series that nobody identified yet: find what they are and record them. The library cannot tell when a series has later volumes than the last one it has: a series without gap may still be incomplete. Administrators only.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function __invoke(
        #[Schema(description: 'Only this series, as written by list_series')]
        string $serie = '',
        #[Schema(description: 'At most this many missing books, and this many series with gaps', minimum: 1, maximum: 1000)]
        int $limit = 100,
    ): array {
        $this->requireAdmin($this->security, 'Only an administrator can see the missing books.');
        $limit = max(1, min(1000, $limit));
        $serie = trim($serie);

        $open = $this->missingBooks->findOpen($serie === '' ? null : $serie);
        $gaps = [];
        foreach ($this->seriesHealth->library()['series'] as $name => $report) {
            $name = (string) $name;
            if ($report['unidentified'] === [] || ($serie !== '' && mb_strtolower($name) !== mb_strtolower($serie))) {
                continue;
            }
            $gaps[] = [
                'serie' => $name,
                'books' => $report['volumes'],
                'highest' => $report['highest'],
                'number_count' => count($report['unidentified']),
                'numbers' => array_slice($report['unidentified'], 0, self::LISTED_NUMBERS),
            ];
        }

        return [
            'missing_book_count' => count($open),
            'missing_books' => array_map(MissingBookView::of(...), array_slice($open, 0, $limit)),
            'gap_count' => count($gaps),
            'gaps' => array_slice($gaps, 0, $limit),
        ];
    }
}
