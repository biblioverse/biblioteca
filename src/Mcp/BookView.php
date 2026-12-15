<?php

namespace App\Mcp;

use App\Entity\Book;
use App\Metadata\Thema\ThemaScheme;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * How books are shown to MCP clients.
 */
class BookView
{
    public function __construct(private readonly UrlGeneratorInterface $urlGenerator, private readonly ThemaScheme $themaScheme)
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
            'age_category' => $book->getAgeCategory()?->name,
            'format' => $book->getExtension(),
            'pages' => $book->getPageNumber(),
            'verified' => $book->isVerified(),
            'summary' => $book->getSummary(),
            'thema' => $this->thema($book),
        ];
    }

    /**
     * @return list<array{code: string, heading: string}>
     */
    public function thema(Book $book): array
    {
        return array_map(fn (string $code): array => ['code' => $code, 'heading' => $this->themaScheme->label($code)], $book->getThema());
    }
}
