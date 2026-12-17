<?php

namespace App\Mcp\Tool;

use App\Entity\Book;
use App\Mcp\BookView;
use App\Metadata\Tags\TagCatalog;
use App\Repository\BookRepository;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;

class UpdateTagsTool
{
    public const int MAX_TAGS = 8;

    public function __construct(
        private readonly BookRepository $bookRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly BookView $bookView,
        private readonly TagCatalog $catalog,
    ) {
    }

    /**
     * @param list<string> $tags
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'update_tags',
        description: 'Replace the tags of a book: a tag of each required kind of list_tag_kinds (at most one of a single kind), plus a few about themes, setting, period, form and audience, in the language get_book gives. Reuse the spelling of list_tags and never give a parent tag (is_parent): give its most precise sub-tag. Never use the title, the series or an author as a tag. The answer lists what is still wrong (tag_issues). Verified books were checked by a librarian: only change them when asked.',
    )]
    public function __invoke(
        int $bookId,
        #[Schema(items: ['type' => 'string'], minItems: 1, maxItems: self::MAX_TAGS)]
        array $tags,
    ): array {
        $book = $this->bookRepository->find($bookId);
        if (!$book instanceof Book) {
            throw new ToolCallException(sprintf('No book with id %d.', $bookId));
        }

        $tags = $this->normalize($book, array_values(array_filter($tags, is_string(...))));
        if ($tags === []) {
            throw new ToolCallException('No usable tag: tags must be short, and not the title, the series or an author.');
        }
        $book->setTags($tags);
        $this->entityManager->flush();

        return $this->bookView->brief($book) + ['tag_issues' => $this->bookView->tagIssues($book)];
    }

    /**
     * @param list<string> $tags
     *
     * @return list<string>
     */
    private function normalize(Book $book, array $tags): array
    {
        // The library's spelling wins: "science-fiction" becomes "Science-fiction" if that is how it is written
        $existing = [];
        foreach ($this->catalog->all() as $key => $entry) {
            $existing[(string) $key] = $entry['name'];
        }
        $forbidden = array_map(mb_strtolower(...), [...$book->getAuthors(), $book->getTitle(), (string) $book->getSerie()]);

        $result = [];
        foreach ($tags as $tag) {
            $tag = trim((string) preg_replace('/\s+/u', ' ', trim($tag, " \t\n#.,;")));
            $key = mb_strtolower($tag);
            if ($tag === '' || mb_strlen($tag) > 40 || in_array($key, $forbidden, true)) {
                continue;
            }
            $result[$key] = $tag;
        }
        // The tags of the books, only when some are unknown to the catalog: reading every book's tags is slow
        if (array_diff_key($result, $existing) !== []) {
            foreach ($this->bookRepository->getAllTags() as $tag) {
                $existing[mb_strtolower((string) $tag['item'])] ??= (string) $tag['item'];
            }
        }
        foreach ($result as $key => $tag) {
            $result[$key] = $existing[$key] ?? $tag;
        }

        return array_slice(array_values($result), 0, self::MAX_TAGS);
    }
}
