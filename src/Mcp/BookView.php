<?php

namespace App\Mcp;

use App\Entity\Book;
use App\Metadata\Tags\TagCatalog;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * How books are shown to MCP clients.
 */
class BookView
{
    public function __construct(private readonly UrlGeneratorInterface $urlGenerator, private readonly TagCatalog $tagCatalog)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function brief(Book $book): array
    {
        return [
            'id' => $book->getId(),
            'title' => $book->getTitle(),
            'authors' => array_values($book->getAuthors()),
            'serie' => $book->getSerie(),
            'serie_index' => $book->getSerieIndex(),
            'tags' => array_values($book->getTags() ?? []),
            'language' => $book->getLanguage(),
            'library' => $book->getLibrary()?->getName(),
            // Where the file is in the library: its folders often tell the series or the language that the metadata lacks
            'path' => $book->getFilePath(),
            'url' => $this->urlGenerator->generate('app_book', ['book' => $book->getId(), 'slug' => $book->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function full(Book $book): array
    {
        return $this->brief($book) + [
            'publisher' => $book->getPublisher(),
            'published' => $book->getPublishDate()?->format('Y-m-d'),
            'format' => $book->getExtension(),
            'pages' => $book->getPageNumber(),
            'verified' => $book->isVerified(),
            'summary' => $book->getSummary(),
            'tag_issues' => $this->tagIssues($book),
        ];
    }

    /**
     * What is wrong with the book's tags, in words.
     *
     * @return list<string>
     */
    public function tagIssues(Book $book): array
    {
        return array_map(static fn (array $issue): string => match ($issue['type']) {
            'parent' => sprintf('"%s" is a parent tag: replace it with one of its sub-tags (%s)', $issue['tag'], implode(', ', $issue['subtags'])),
            'missing' => sprintf('no %s tag: add one', $issue['kind']),
            'several' => sprintf('several %s tags (%s): keep one', $issue['kind'], implode(', ', $issue['tags'])),
            'unsorted' => sprintf('tags without kind, prefer known tags: %s', implode(', ', $issue['tags'])),
        }, $this->tagCatalog->issues($book->getTags() ?? []));
    }
}
