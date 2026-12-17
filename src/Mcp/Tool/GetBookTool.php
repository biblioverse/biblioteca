<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Entity\Book;
use App\Entity\User;
use App\Mcp\BookView;
use App\Metadata\BookFileReader;
use App\Metadata\LanguagePolicy;
use App\Metadata\Quality\SummaryInspector;
use App\Metadata\Quality\SummaryIssue;
use App\Repository\BookRepository;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Symfony\Bundle\SecurityBundle\Security;

class GetBookTool
{
    public function __construct(
        private readonly BookRepository $bookRepository,
        private readonly BookView $bookView,
        private readonly BookFileReader $bookFileReader,
        private readonly LanguagePolicy $languagePolicy,
        private readonly Security $security,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'get_book',
        description: 'Everything known about a book: its metadata, the problems of its current summary, the language summaries and tags must be written in, and what its file says ("book_file": the publisher description, subjects, ISBN and the opening text). Write summaries and tags from the book file; when it says too little, search the web for this exact book (use the ISBN) if you can, otherwise skip the book.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function __invoke(
        #[Schema(description: 'Book id')]
        int $id,
        #[Schema(description: 'Also return what the book file says: publisher description, subjects, ISBN and opening text')]
        bool $includeBookFile = true,
    ): array {
        $book = $this->bookRepository->find($id);
        if (!$book instanceof Book) {
            throw new ToolCallException(sprintf('No book with id %d.', $id));
        }
        $user = $this->security->getUser();
        $language = $this->languagePolicy->forBook($book, $user instanceof User ? $user : null) ?? 'en';

        $data = $this->bookView->full($book) + [
            'summary_problems' => array_map(static fn (SummaryIssue $i) => $i->value, SummaryInspector::inspect($book->getSummary(), $language)),
            'write_in_language' => $language,
        ];

        if ($includeBookFile) {
            $data['book_file'] = $this->bookFileReader->read($book);
        }

        return $data;
    }
}
