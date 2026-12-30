<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Entity\Book;
use App\Entity\MissingBook;
use App\Entity\User;
use App\Mcp\MissingBookView;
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
        description: 'Record volumes of a series that the library does not have, so that the user knows what to find to complete it: they appear on the page of the series and in the list of missing books, and leave them once the volume is added to the library. Only record published volumes you are sure exist (from a web search or a source given by the user), in the language and edition of the volumes the library has, with the numbering it uses. Volumes the library already has are refused. Recording the same series and position again corrects the entry: fields left out are kept. Up to 100 volumes at once. Administrators only.',
    )]
    public function __invoke(
        #[Schema(description: 'A series of the library, as written by list_series')]
        string $serie,
        #[Schema(
            items: ['type' => 'object', 'properties' => [
                'serieIndex' => ['type' => 'number', 'exclusiveMinimum' => 0, 'description' => 'Position in the series'],
                'title' => ['type' => 'string', 'description' => 'Title of the volume, without the series or the number'],
                'authors' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Full author names, as written in the library'],
                'isbn' => ['type' => 'string', 'description' => 'ISBN-10 or ISBN-13, only when a source gives it'],
                'publisher' => ['type' => 'string'],
                'year' => ['type' => 'integer', 'description' => 'Year of publication'],
                'note' => ['type' => 'string', 'description' => 'What helps to find it: edition, out of print, where the information comes from…'],
            ], 'required' => ['serieIndex', 'title']],
            minItems: 1,
            maxItems: self::MAX_BOOKS,
        )]
        array $books,
    ): array {
        $this->requireAdmin($this->security, 'Only an administrator can record missing books.');
        $serie = trim($serie);
        $volumes = $serie === '' ? [] : $this->bookRepository->findBy(['serie' => $serie], ['serieIndex' => 'ASC']);
        if ($volumes === []) {
            throw new ToolCallException(sprintf('No series "%s" in the library: use a name of list_series.', $serie));
        }
        // The spelling of the library, whatever the case of the one given
        $serie = (string) $volumes[0]->getSerie();
        $owned = [];
        foreach ($volumes as $volume) {
            $owned[(string) $volume->getSerieIndex()] = $volume;
        }
        $known = [];
        foreach ($this->missingBooks->findBy(['serie' => $serie]) as $missing) {
            $known[(string) $missing->getSerieIndex()] = $missing;
        }

        $recorded = [];
        $refused = [];
        foreach (array_slice($books, 0, self::MAX_BOOKS) as $item) {
            $item = is_array($item) ? $item : [];
            $index = is_numeric($item['serieIndex'] ?? null) ? (float) $item['serieIndex'] : 0.0;
            $title = self::text($item, 'title') ?? '';
            $isbn = self::text($item, 'isbn');
            $isbn = $isbn === null ? null : strtoupper((string) preg_replace('/[\s\-‐-―]+/u', '', $isbn));
            $year = $item['year'] ?? null;
            $reason = match (true) {
                $index <= 0.0 || !is_finite($index) => 'a position above 0 is needed ("serieIndex")',
                $title === '' => 'a title is needed',
                isset($owned[(string) $index]) => $this->ownedReason($owned[(string) $index]),
                mb_strlen($title) > 255 || mb_strlen(self::text($item, 'publisher') ?? '') > 255 => 'the title and the publisher have at most 255 characters',
                $isbn !== null && $isbn !== '' && count($this->validator->validate($isbn, new Isbn())) > 0 => sprintf('"%s" is not a valid ISBN: check it, or leave it out', $isbn),
                $year !== null && (!is_int($year) || $year < 1000 || $year > 9999) => '"year" must be a year of 4 digits',
                default => null,
            };
            if ($reason !== null) {
                $refused[] = ['serie_index' => $item['serieIndex'] ?? null, 'title' => $title, 'reason' => $reason];
                continue;
            }

            $missing = $known[(string) $index] ?? null;
            if ($missing === null) {
                $missing = $known[(string) $index] = new MissingBook($serie, $index, $title);
                $this->entityManager->persist($missing);
            }
            $missing->setTitle($title);
            if (is_array($item['authors'] ?? null)) {
                $missing->setAuthors(array_values(array_unique(array_filter(array_map(trim(...), array_filter($item['authors'], is_string(...))), static fn (string $author): bool => $author !== ''))));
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
            $recorded[(string) $index] = $missing;
        }
        if ($recorded === []) {
            throw new ToolCallException('Nothing recorded: '.implode('; ', array_map(static fn (array $r): string => sprintf('"%s": %s', $r['title'], $r['reason']), $refused)));
        }
        $this->entityManager->flush();

        $user = $this->security->getUser();
        $this->logger->notice('Missing books of {serie} recorded through MCP by {user}: {numbers}', [
            'serie' => $serie,
            'user' => $user instanceof User ? $user->getUserIdentifier() : 'unknown',
            'numbers' => implode(', ', array_keys($recorded)),
        ]);

        return [
            'recorded' => array_map(MissingBookView::of(...), array_values($recorded)),
            'refused' => $refused,
            'url' => $this->urlGenerator->generate('app_missing_books', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ];
    }

    private function ownedReason(Book $book): string
    {
        return sprintf('the library has this volume: book %d, "%s"', $book->getId(), $book->getTitle());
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
