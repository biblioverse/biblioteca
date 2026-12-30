<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Entity\MissingBook;
use App\Entity\User;
use App\Mcp\MissingBookView;
use App\Metadata\StandaloneMissingBooks;
use App\Repository\BookRepository;
use App\Repository\MissingBookRepository;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Constraints\Isbn;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class AddMissingBooksTool
{
    use LibraryWideChange;

    public const int MAX_BOOKS = 100;

    public function __construct(
        private readonly MissingBookRepository $missingBooks,
        private readonly StandaloneMissingBooks $standaloneBooks,
        private readonly BookRepository $bookRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly Security $security,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<mixed> $books
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'add_missing_books',
        description: 'Record books that the library does not have, so that the user knows what to find: volumes completing a series of the library (give "serie", and the "serieIndex" of each book), or standalone books (leave "serie" out, and give their authors). They appear in the list of missing books, the volumes also on the page of their series, and leave it once the book is added to the library. Only record published books you are sure exist (from a web search or a source given by the user); volumes in the language and edition of those the library has, with the numbering it uses. Books the library already has are refused. Recording the same series and position again, or the same title and author for a standalone book, corrects the entry: fields left out are kept. Up to 100 books at once, of one series or all standalone. Administrators only.',
    )]
    public function __invoke(
        #[Schema(
            items: ['type' => 'object', 'properties' => [
                'serieIndex' => ['type' => 'number', 'exclusiveMinimum' => 0, 'description' => 'Position in the series; required with "serie", not allowed without it'],
                'title' => ['type' => 'string', 'description' => 'Title of the book, without the series or the number'],
                'authors' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Full author names, as written in the library; required for a standalone book'],
                'isbn' => ['type' => 'string', 'description' => 'ISBN-10 or ISBN-13, only when a source gives it'],
                'publisher' => ['type' => 'string'],
                'year' => ['type' => 'integer', 'description' => 'Year of publication'],
                'note' => ['type' => 'string', 'description' => 'What helps to find it: edition, out of print, where the information comes from…'],
            ], 'required' => ['title']],
            minItems: 1,
            maxItems: self::MAX_BOOKS,
        )]
        array $books,
        #[Schema(description: 'The series these volumes complete, as written by list_series; leave it out for standalone books')]
        string $serie = '',
    ): array {
        $this->requireAdmin($this->security, 'Only an administrator can record missing books.');
        $serie = trim($serie);
        $standalone = $serie === '';
        $books = array_map(static fn (mixed $item): array => is_array($item) ? $item : [], array_slice($books, 0, self::MAX_BOOKS));
        [$serie, $owned, $known] = $standalone ? [null, $this->ownedStandalone($books), $this->missingBooks->findStandalone()] : $this->volumesOf($serie);

        $recorded = [];
        $refused = [];
        foreach ($books as $position => $item) {
            $index = is_numeric($item['serieIndex'] ?? null) ? (float) $item['serieIndex'] : 0.0;
            $title = self::text($item, 'title') ?? '';
            $authors = self::authors($item);
            $isbn = self::text($item, 'isbn');
            $isbn = $isbn === null ? null : strtoupper((string) preg_replace('/[\s\-‐-―]+/u', '', $isbn));
            $year = $item['year'] ?? null;
            $ownedBook = $owned[$standalone ? $position : (string) $index] ?? null;
            $reason = match (true) {
                $standalone && ($item['serieIndex'] ?? null) !== null => 'a position needs its series ("serie"); leave it out for a standalone book',
                !$standalone && ($index <= 0.0 || !is_finite($index)) => 'a position above 0 is needed ("serieIndex")',
                $title === '' => 'a title is needed',
                $standalone && ($authors ?? []) === [] => 'a standalone book needs its authors: they tell it from the other books with this title',
                $ownedBook !== null => sprintf('the library has this %s: book %d, "%s"', $standalone ? 'book' : 'volume', $ownedBook['id'], $ownedBook['title']),
                mb_strlen($title) > 255 || mb_strlen(self::text($item, 'publisher') ?? '') > 255 => 'the title and the publisher have at most 255 characters',
                $isbn !== null && $isbn !== '' && count($this->validator->validate($isbn, new Isbn())) > 0 => sprintf('"%s" is not a valid ISBN: check it, or leave it out', $isbn),
                $year !== null && (!is_int($year) || $year < 1000 || $year > 9999) => '"year" must be a year of 4 digits',
                default => null,
            };
            if ($reason !== null) {
                $refused[] = ['serie_index' => $item['serieIndex'] ?? null, 'title' => $title, 'reason' => $reason];
                continue;
            }

            $new = new MissingBook($title, $serie, $standalone ? null : $index)->setAuthors($authors ?? []);
            $missing = array_find($known, fn (MissingBook $other): bool => $standalone ? $this->standaloneBooks->isSame($other, $new) : $other->getSerieIndex() === $index);
            if ($missing === null) {
                $missing = $known[] = $new;
                $this->entityManager->persist($missing);
            }
            $missing->setTitle($title);
            if ($authors !== null) {
                $missing->setAuthors($authors);
            }
            if ($isbn !== null) {
                $missing->setIsbn($isbn === '' ? null : $isbn);
            }
            $publisher = self::text($item, 'publisher');
            if ($publisher !== null) {
                $missing->setPublisher($publisher === '' ? null : $publisher);
            }
            if ($year !== null) {
                $missing->setYear($year);
            }
            $note = self::text($item, 'note');
            if ($note !== null) {
                $missing->setNote($note === '' ? null : $note);
            }
            $recorded[spl_object_id($missing)] = $missing;
        }
        if ($recorded === []) {
            throw new ToolCallException('Nothing recorded: '.implode('; ', array_map(static fn (array $r): string => sprintf('"%s": %s', $r['title'], $r['reason']), $refused)));
        }
        $this->entityManager->flush();

        $user = $this->security->getUser();
        $this->logger->notice('Missing books ({serie}) recorded through MCP by {user}: {books}', [
            'serie' => $serie ?? 'standalone',
            'user' => $user instanceof User ? $user->getUserIdentifier() : 'unknown',
            'books' => implode(', ', array_map(static fn (MissingBook $missing): string => $missing->getSerieIndex() === null ? $missing->getTitle() : (string) $missing->getSerieIndex(), $recorded)),
        ]);

        return [
            'recorded' => array_map(MissingBookView::of(...), array_values($recorded)),
            'refused' => $refused,
            'url' => $this->urlGenerator->generate('app_missing_books', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ];
    }

    /**
     * @return array{string, array<int|string, array{id: ?int, title: string}>, list<MissingBook>} the series as the library
     *                                                                                             writes it, its volumes by position, and those recorded as missing
     */
    private function volumesOf(string $serie): array
    {
        $volumes = $this->bookRepository->findBy(['serie' => $serie], ['serieIndex' => 'ASC']);
        if ($volumes === []) {
            throw new ToolCallException(sprintf('No series "%s" in the library: use a name of list_series, or leave "serie" out to record standalone books.', $serie));
        }
        // The spelling of the library, whatever the case of the one given
        $serie = (string) $volumes[0]->getSerie();
        $owned = [];
        foreach ($volumes as $volume) {
            $owned[(string) $volume->getSerieIndex()] = ['id' => $volume->getId(), 'title' => $volume->getTitle()];
        }

        return [$serie, $owned, $this->missingBooks->findBy(['serie' => $serie])];
    }

    /**
     * @param list<array<mixed>> $items
     *
     * @return array<int, array{id: int, title: string}> the books the library has, by position in the list
     */
    private function ownedStandalone(array $items): array
    {
        return $this->standaloneBooks->owned(array_map(static fn (array $item): MissingBook => new MissingBook(self::text($item, 'title') ?? '')->setAuthors(self::authors($item) ?? []), $items));
    }

    /**
     * @param array<mixed> $item
     *
     * @return list<string>|null null when the authors were not given
     */
    private static function authors(array $item): ?array
    {
        if (!is_array($item['authors'] ?? null)) {
            return null;
        }

        return array_values(array_unique(array_filter(array_map(trim(...), array_filter($item['authors'], is_string(...))), static fn (string $author): bool => $author !== '')));
    }

    /**
     * @param array<mixed> $item
     *
     * @return string|null null when the field was not given
     */
    private static function text(array $item, string $field): ?string
    {
        return is_string($item[$field] ?? null) ? trim($item[$field]) : null;
    }
}
