<?php

namespace App\Tests\Mcp;

use App\DataFixtures\TagFixture;
use App\DataFixtures\UserFixture;
use App\Entity\AuthorAlias;
use App\Entity\Book;
use App\Entity\Tag;
use App\Entity\TagKind;
use App\Entity\User;
use App\Mcp\Tool\CreateTagKindTool;
use App\Mcp\Tool\GetBookTool;
use App\Mcp\Tool\ListAuthorsTool;
use App\Mcp\Tool\ListBooksNeedingWorkTool;
use App\Mcp\Tool\ListSeriesTool;
use App\Mcp\Tool\ListTagKindsTool;
use App\Mcp\Tool\ListTagsTool;
use App\Mcp\Tool\MergeAuthorsTool;
use App\Mcp\Tool\MergeSeriesTool;
use App\Mcp\Tool\MergeTagsTool;
use App\Mcp\Tool\OrganizeTagsTool;
use App\Mcp\Tool\RemoveTagsTool;
use App\Mcp\Tool\SearchBooksTool;
use App\Mcp\Tool\SetVerifiedTool;
use App\Mcp\Tool\UpdateMetadataTool;
use App\Mcp\Tool\UpdateSummaryTool;
use App\Mcp\Tool\UpdateTagsTool;
use App\Metadata\Authors\AuthorAliases;
use App\Metadata\Tags\TagCatalog;
use App\Metadata\Tags\TagEditor;
use App\Repository\BookRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

class McpToolsTest extends KernelTestCase
{
    public const string SUMMARY = 'A sailor tries to return home after a long war. He crosses seas full of monsters and angry gods, while his wife resists the suitors who invade their house and his son sets out to find him.';

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $user = $this->service(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'mcp', $user->getRoles()));
    }

    #[\Override]
    protected function tearDown(): void
    {
        // Put back what the tests changed
        $book = $this->odyssey();
        $book->setSummary(null);
        $book->setTags(null);
        $book->setAuthors(['Homer']);
        $book->setSerie(null);
        $book->setSerieIndex(null);
        $book->setVerified(false);
        $book->setLanguage('en');
        $book->setPublisher('Public domain');
        $book->setPublishDate(new \DateTimeImmutable('1999-04-01'));
        $em = $this->service(EntityManagerInterface::class);
        $em->flush();
        // A title change makes a new slug: the smoke test opens the fixture's URL
        $em->createQueryBuilder()->update(Book::class, 'b')->set('b.slug', ':slug')->where('b.id = :id')->setParameter('slug', 'the-odyssey')->setParameter('id', $book->getId())->getQuery()->execute();
        // Merges remember the spellings they replace: forget them, the next tests merge again
        $em->createQueryBuilder()->delete(AuthorAlias::class, 'a')->getQuery()->execute();
        $this->service(AuthorAliases::class)->reset();
        $em->createQueryBuilder()->update(Tag::class, 't')->set('t.parent', 'NULL')->where('t.nameKey NOT IN (:fixtures)')->setParameter('fixtures', TagFixture::NAME_KEYS)->getQuery()->execute();
        // The fixtures' tags stay
        $em->createQueryBuilder()->delete(Tag::class, 't')->where('t.nameKey NOT IN (:fixtures)')->setParameter('fixtures', TagFixture::NAME_KEYS)->getQuery()->execute();
        $em->createQueryBuilder()->delete(TagKind::class, 'k')->where('k.name LIKE :name')->setParameter('name', 'Test %')->getQuery()->execute();
        $this->service(TagCatalog::class)->reset();
        // The tags page of the next tests must not ask for a reindex
        $editor = $this->service(TagEditor::class);
        if ($editor->isReindexNeeded()) {
            $editor->reindexAll(0, PHP_INT_MAX);
        }
        parent::tearDown();
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = static::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    private function odyssey(): Book
    {
        $book = $this->service(BookRepository::class)->findOneBy(['title' => 'The Odyssey']);
        self::assertInstanceOf(Book::class, $book);

        return $book;
    }

    public function testSearchAndRead(): void
    {
        $result = ($this->service(SearchBooksTool::class))('homer');
        self::assertSame(1, $result['found']);
        self::assertIsArray($result['books']);
        self::assertSame('The Odyssey', $this->at($result, 'books.0.title'));
        self::assertIsString($this->at($result, 'books.0.url'));
        self::assertStringContainsString('/books/', $this->at($result, 'books.0.url'));

        $filtered = ($this->service(SearchBooksTool::class))(series: ['test']);
        self::assertSame(3, $filtered['found']);

        $book = ($this->service(GetBookTool::class))((int) $this->odyssey()->getId());
        self::assertSame('en', $book['write_in_language']);
        self::assertSame(['Homer'], $book['authors']);
        self::assertSame($this->odyssey()->getBookFilename(), $book['path'], 'A book at the root of the library has no folder in its path');
        self::assertIsString(self::at($book, 'book_file.opening_text'));

        $this->expectException(ToolCallException::class);
        ($this->service(GetBookTool::class))(999999);
    }

    public function testListsOfWork(): void
    {
        $result = ($this->service(ListBooksNeedingWorkTool::class))('missing_summary', 2);
        self::assertIsArray($result['books']);
        self::assertCount(2, $result['books']);
        self::assertSame(['empty'], $this->at($result, 'books.0.problems'));
        self::assertIsInt($result['next_after_id']);

        $next = ($this->service(ListBooksNeedingWorkTool::class))('missing_summary', 2, $result['next_after_id']);
        self::assertIsArray($next['books']);
        self::assertNotSame($this->at($result, 'books.0.id'), $this->at($next, 'books.0.id'));

        $tags = ($this->service(ListTagsTool::class))();
        self::assertContains('Book', array_column($tags, 'tag'));

        $filtered = ($this->service(ListTagsTool::class))(contains: ' BOO ');
        self::assertContains('Book', array_column($filtered, 'tag'));
        self::assertSame([], array_filter(array_column($filtered, 'tag'), static fn (string $t) => !str_contains(mb_strtolower($t), 'boo')));
        self::assertLessThan(count($tags), count($filtered));
    }

    public function testUpdateSummary(): void
    {
        $tool = $this->service(UpdateSummaryTool::class);
        $id = (int) $this->odyssey()->getId();

        foreach ([
            'Here is a summary:' => 'empty',
            'Un marin tente de rentrer chez lui après une longue guerre. Il traverse des mers pleines de monstres et de dieux, pendant que sa femme résiste aux prétendants et que son fils part à sa recherche.' => 'expected language (en)',
            "I'm sorry, but I could not find any information about this book. ".self::SUMMARY => 'refusal',
        ] as $summary => $reason) {
            try {
                $tool($id, $summary);
                self::fail('Accepted: '.$summary);
            } catch (ToolCallException $e) {
                self::assertStringContainsString($reason, $e->getMessage());
            }
        }
        self::assertNull($this->odyssey()->getSummary(), 'Refused summaries change nothing');

        // Cleaned before being saved
        $result = $tool($id, "Here is a summary:\n\n**".self::SUMMARY.'**');
        self::assertSame(self::SUMMARY, $result['summary']);
        $this->service(EntityManagerInterface::class)->clear();
        self::assertSame(self::SUMMARY, $this->odyssey()->getSummary());

        // An empty summary removes a wrong one
        self::assertNull($tool($id, '  ')['summary']);
        self::assertNull($this->odyssey()->getSummary());
    }

    public function testOrganizeTags(): void
    {
        $kinds = ($this->service(ListTagKindsTool::class))();
        self::assertContains(['kind' => 'Genre', 'required' => true, 'single' => false, 'subtags_only' => true, 'tags' => 0], $kinds);

        $result = ($this->service(OrganizeTagsTool::class))([
            ['tag' => 'zz cosy mystery', 'parent' => 'Zz Mystery'],
            ['tag' => 'Zz Mystery', 'kind' => 'genre'],
            ['tag' => 'Zz Other', 'kind' => 'Nope'],
        ]);
        self::assertSame([['tag' => 'Zz Cosy Mystery', 'kind' => null, 'parent' => 'Zz Mystery'], ['tag' => 'Zz Mystery', 'kind' => 'Genre', 'parent' => null]], $result['organized']);
        self::assertSame([['tag' => 'Zz Other', 'reason' => 'unknown kind "nope"']], $result['refused']);

        $tags = ($this->service(ListTagsTool::class))(kind: 'Genre');
        self::assertContains(['tag' => 'Zz Cosy Mystery', 'books' => 0, 'kind' => 'Genre', 'parent' => 'Zz Mystery', 'is_parent' => false, 'use_subtags' => false], $tags);
        self::assertContains(['tag' => 'Zz Mystery', 'books' => 0, 'kind' => 'Genre', 'parent' => null, 'is_parent' => true, 'use_subtags' => true], $tags);

        // A parent tag on a book is reported, and the book is listed as needing work
        $id = (int) $this->odyssey()->getId();
        $answer = ($this->service(UpdateTagsTool::class))($id, ['Zz Mystery']);
        self::assertSame(['"Zz Mystery" is a parent tag: replace it with one of its sub-tags (Zz Cosy Mystery)'], $answer['tag_issues']);
        $work = ($this->service(ListBooksNeedingWorkTool::class))('tag_issues', 100);
        self::assertIsArray($work['books']);
        self::assertContains($id, array_column($work['books'], 'id'));
        self::assertSame([], ($this->service(UpdateTagsTool::class))($id, ['Zz Cosy Mystery'])['tag_issues']);
    }

    public function testCreateTagKind(): void
    {
        $editor = $this->service(TagEditor::class);
        $editor->reindexAll(0, PHP_INT_MAX);
        self::assertFalse($editor->isReindexNeeded());

        $result = ($this->service(CreateTagKindTool::class))('  Test   Format ', single: true);
        self::assertSame(['kind' => 'Test Format', 'required' => false, 'single' => true, 'subtags_only' => false], $result);
        self::assertContains(['kind' => 'Test Format', 'required' => false, 'single' => true, 'subtags_only' => false, 'tags' => 0], ($this->service(ListTagKindsTool::class))());
        self::assertTrue($editor->isReindexNeeded(), 'A rule on the new kind changes the search marks of the books');

        $organized = ($this->service(OrganizeTagsTool::class))([['tag' => 'Zz Manga', 'kind' => 'test format']]);
        self::assertSame([['tag' => 'Zz Manga', 'kind' => 'Test Format', 'parent' => null]], $organized['organized']);

        foreach (['test format' => 'already exists', 'genre' => 'already exists', ' ' => 'needs a name'] as $name => $reason) {
            try {
                ($this->service(CreateTagKindTool::class))($name);
                self::fail(sprintf('The kind "%s" should be refused', $name));
            } catch (ToolCallException $e) {
                self::assertStringContainsString($reason, $e->getMessage());
            }
        }
    }

    public function testCreateTagKindIsForAdministrators(): void
    {
        $user = $this->service(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'mcp', ['ROLE_USER']));

        $this->expectException(ToolCallException::class);
        ($this->service(CreateTagKindTool::class))('Test Refused');
    }

    public function testUpdateTagsAndMetadata(): void
    {
        $id = (int) $this->odyssey()->getId();

        $result = ($this->service(UpdateTagsTool::class))($id, ['book', '#Epic poetry.', 'Homer', 'The Odyssey', '  ', str_repeat('a', 41)]);
        self::assertSame(['Book', 'Epic Poetry'], $result['tags']);
        self::assertSame([
            ['tag' => 'Homer', 'reason' => 'is an author'],
            ['tag' => 'The Odyssey', 'reason' => 'is the title'],
            ['tag' => str_repeat('a', 41), 'reason' => 'is longer than 40 characters'],
        ], $result['dropped']);

        $result = ($this->service(UpdateTagsTool::class))($id, ['Mcp 1', 'Mcp 2', 'Mcp 3', 'Mcp 4', 'Mcp 5', 'Mcp 6', 'Mcp 7', 'Mcp 8', 'Mcp 9']);
        self::assertIsArray($result['tags']);
        self::assertCount(UpdateTagsTool::MAX_TAGS, $result['tags']);
        self::assertSame([['tag' => 'Mcp 9', 'reason' => 'is over the limit of 8 tags']], $result['dropped']);

        try {
            ($this->service(UpdateTagsTool::class))($id, ['the odyssey']);
            self::fail('A title alone is no usable tag.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('"the odyssey" is the title', $e->getMessage());
        }

        $result = ($this->service(UpdateMetadataTool::class))($id, authors: ['Homère', ' '], serie: 'Greek epics', serieIndex: 2.0);
        self::assertSame(['Homère'], $result['authors']);
        self::assertSame('Greek epics', $result['serie']);
        self::assertEqualsWithDelta(2.0, $result['serie_index'], 0.001);

        // Out of the numbering, still in the series
        $result = ($this->service(UpdateMetadataTool::class))($id, removeSerieIndex: true);
        self::assertSame('Greek epics', $result['serie']);
        self::assertNull($result['serie_index']);
        try {
            ($this->service(UpdateMetadataTool::class))($id, serieIndex: 1.0, removeSerieIndex: true);
            self::fail('serieIndex and removeSerieIndex together must be refused.');
        } catch (ToolCallException) {
        }

        ($this->service(UpdateMetadataTool::class))($id, serie: '');
        self::assertNull($this->odyssey()->getSerie());

        $result = ($this->service(UpdateMetadataTool::class))($id, title: ' The Odysey ');
        self::assertSame('The Odysey', $result['title']);
        ($this->service(UpdateMetadataTool::class))($id, title: 'The Odyssey');
        self::assertSame($id, $this->odyssey()->getId());

        try {
            ($this->service(UpdateMetadataTool::class))($id, title: ' ');
            self::fail('An empty title must be refused.');
        } catch (ToolCallException) {
        }

        $result = ($this->service(UpdateMetadataTool::class))($id, language: ' FR ');
        self::assertSame('fr', $result['language']);
        try {
            ($this->service(UpdateMetadataTool::class))($id, language: 'french');
            self::fail('A language must be a two-letter code.');
        } catch (ToolCallException) {
        }
        self::assertSame('fr', $this->odyssey()->getLanguage());
        ($this->service(UpdateMetadataTool::class))($id, language: '');
        self::assertNull($this->odyssey()->getLanguage());

        $result = ($this->service(UpdateMetadataTool::class))($id, publisher: '  Penguin   Classics ', publishDate: '2003-01-30');
        self::assertSame('Penguin Classics', $result['publisher']);
        self::assertSame('2003-01-30', $result['published']);
        foreach (['2003', '2003-02-30', '30.01.2003'] as $date) {
            try {
                ($this->service(UpdateMetadataTool::class))($id, publishDate: $date);
                self::fail(sprintf('The date "%s" must be refused.', $date));
            } catch (ToolCallException $e) {
                self::assertStringContainsString('YYYY-MM-DD', $e->getMessage());
            }
        }
        $result = ($this->service(UpdateMetadataTool::class))($id, publisher: '', publishDate: '');
        self::assertNull($result['publisher']);
        self::assertNull($result['published']);

        $this->expectException(ToolCallException::class);
        ($this->service(UpdateMetadataTool::class))($id);
    }

    public function testMergeAndRemoveTags(): void
    {
        $book = $this->odyssey();
        $book->setTags(['Mcp sea voyage', 'MCP SEA VOYAGES', 'Mcp epic', 'Mcp general']);
        $this->service(EntityManagerInterface::class)->flush();

        $result = ($this->service(MergeTagsTool::class))(['mcp sea voyage', 'Mcp sea voyages'], 'Mcp voyage', dryRun: true);
        self::assertSame(1, $result['book_count']);
        self::assertSame('The Odyssey', $this->at($result, 'books.0.title'));
        self::assertContains('Mcp Sea Voyage', $this->odyssey()->getTags() ?? []);

        $result = ($this->service(MergeTagsTool::class))(['mcp sea voyage', 'Mcp sea voyages'], 'Mcp voyage');
        self::assertSame(1, $result['book_count']);
        self::assertSame(['Mcp Voyage', 'Mcp Epic', 'Mcp General'], $this->odyssey()->getTags());

        $result = ($this->service(RemoveTagsTool::class))(['mcp general', 'not a tag']);
        self::assertSame(1, $result['book_count']);
        self::assertSame(['Mcp Voyage', 'Mcp Epic'], $this->odyssey()->getTags());

        self::assertSame(0, ($this->service(RemoveTagsTool::class))(['not a tag'])['book_count']);

        $this->expectException(ToolCallException::class);
        ($this->service(MergeTagsTool::class))(['Mcp epic'], ' ');
    }

    public function testListAndMergeAuthors(): void
    {
        $book = $this->odyssey();
        $book->setAuthors(['homer', 'HOMER ', 'Homère', 'Mcp Translator']);
        self::assertSame(['Homer', 'Homère', 'Mcp Translator'], $book->getAuthors());
        $this->service(EntityManagerInterface::class)->flush();

        $authors = ($this->service(ListAuthorsTool::class))('hom');
        self::assertContains('Homère', array_column($authors, 'author'));
        self::assertNotContains('Mcp Translator', array_column($authors, 'author'));

        $result = ($this->service(MergeAuthorsTool::class))(['homère', 'Homer'], 'Homer');
        self::assertSame(1, $result['book_count']);
        self::assertSame(['Homer', 'Mcp Translator'], $this->odyssey()->getAuthors());

        $this->expectException(ToolCallException::class);
        ($this->service(MergeAuthorsTool::class))(['Homer'], '  ');
    }

    public function testListAndMergeSeries(): void
    {
        $book = $this->odyssey();
        $book->setSerie('mcp greek EPICS');
        $book->setSerieIndex(2);
        $this->service(EntityManagerInterface::class)->flush();

        self::assertSame([['serie' => 'mcp greek EPICS', 'books' => 1]], ($this->service(ListSeriesTool::class))('mcp greek'));

        $result = ($this->service(MergeSeriesTool::class))(['Mcp Greek Epics'], 'Mcp Greek epics');
        self::assertSame(1, $result['book_count']);
        self::assertSame('Mcp Greek epics', $this->odyssey()->getSerie());
        self::assertEqualsWithDelta(2.0, $this->odyssey()->getSerieIndex(), 0.001);
    }

    public function testVerifyBooks(): void
    {
        $id = (int) $this->odyssey()->getId();
        $ids = function (): array {
            $books = ($this->service(ListBooksNeedingWorkTool::class))('not_verified', 100)['books'];
            self::assertIsArray($books);

            return array_column($books, 'id');
        };
        self::assertContains($id, $ids());

        $result = ($this->service(SetVerifiedTool::class))([$id, 999999]);
        self::assertSame([['id' => $id, 'title' => 'The Odyssey']], $result['changed']);
        self::assertSame([999999], $result['not_found']);
        self::assertTrue($this->odyssey()->isVerified());
        self::assertNotContains($id, $ids());
        self::assertSame([$id], ($this->service(SetVerifiedTool::class))([$id])['unchanged']);

        // Readers can't
        $user = $this->service(UserRepository::class)->findOneBy(['username' => UserFixture::CHILD_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'mcp', $user->getRoles()));
        $this->expectExceptionMessageIsOrContains('Only an administrator');
        ($this->service(SetVerifiedTool::class))([$id], false);
    }

    public function testLibraryWideChangesAreForAdmins(): void
    {
        $user = $this->service(UserRepository::class)->findOneBy(['username' => UserFixture::CHILD_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'mcp', $user->getRoles()));

        $this->expectExceptionMessageIsOrContains('Only an administrator');
        ($this->service(MergeTagsTool::class))(['a'], 'b', dryRun: true);
    }

    public function testHiddenBooksAreNeitherReadNorChanged(): void
    {
        $user = $this->service(UserRepository::class)->findOneBy(['username' => UserFixture::CHILD_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        // Tagged "Adults", which the child's allowed tags leave out
        $hidden = $this->service(BookRepository::class)->findOneBy(['title' => 'Moby Dick']);
        self::assertInstanceOf(Book::class, $hidden);
        $id = (int) $hidden->getId();
        $tags = $hidden->getTags();

        $listed = ($this->service(ListBooksNeedingWorkTool::class))('missing_summary', 100);
        self::assertIsArray($listed['books']);
        self::assertContains($id, array_column($listed['books'], 'id'), 'An administrator sees every book');

        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'mcp', $user->getRoles()));
        $calls = [
            'get_book' => fn (): array => ($this->service(GetBookTool::class))($id),
            'update_metadata' => fn (): array => ($this->service(UpdateMetadataTool::class))($id, title: 'Changed'),
            'update_summary' => fn (): array => ($this->service(UpdateSummaryTool::class))($id, self::SUMMARY),
            'update_tags' => fn (): array => ($this->service(UpdateTagsTool::class))($id, ['All Ages']),
        ];
        foreach ($calls as $tool => $call) {
            try {
                $call();
                self::fail($tool.' reached a hidden book');
            } catch (ToolCallException $e) {
                self::assertSame(sprintf('No book with id %d.', $id), $e->getMessage());
            }
        }

        $book = $this->service(BookRepository::class)->find($id);
        self::assertInstanceOf(Book::class, $book);
        self::assertSame('Moby Dick', $book->getTitle());
        self::assertSame($tags, $book->getTags());

        $listed = ($this->service(ListBooksNeedingWorkTool::class))('missing_summary', 100);
        self::assertIsArray($listed['books']);
        self::assertNotEmpty($listed['books']);
        self::assertNotContains($id, array_column($listed['books'], 'id'));

        // A book the child may see still works
        self::assertSame('The Odyssey', ($this->service(GetBookTool::class))((int) $this->odyssey()->getId())['title']);
    }

    public function testTheListsLeaveOutWhatOnlyHiddenBooksHave(): void
    {
        $authors = fn (): array => array_column(($this->service(ListAuthorsTool::class))(), 'books', 'author');
        $tags = fn (): array => array_column(($this->service(ListTagsTool::class))(), 'books', 'tag');
        $series = fn (): array => array_column(($this->service(ListSeriesTool::class))(), 'books', 'serie');
        self::assertArrayHasKey('Herman Melville', $authors());
        self::assertArrayHasKey('Adults', $tags());
        $books = $tags()['Book'];
        self::assertSame(['test' => 3], array_intersect_key($series(), ['test' => 0]));

        $this->actAsChild();
        self::assertArrayNotHasKey('Herman Melville', $authors());
        self::assertArrayHasKey('Homer', $authors());
        self::assertArrayNotHasKey('Adults', $tags());
        self::assertSame($books - 1, $tags()['Book'], 'Moby Dick is not counted');
        self::assertSame(['test' => 2], array_intersect_key($series(), ['test' => 0]));
    }

    public function testOnlyAdministratorsChangeBooks(): void
    {
        $book = $this->odyssey();
        $id = (int) $book->getId();
        $this->actAsChild();
        $calls = [
            'update_metadata' => fn (): array => ($this->service(UpdateMetadataTool::class))($id, title: 'Changed'),
            'update_summary' => fn (): array => ($this->service(UpdateSummaryTool::class))($id, self::SUMMARY),
            'update_tags' => fn (): array => ($this->service(UpdateTagsTool::class))($id, ['All Ages']),
        ];
        foreach ($calls as $tool => $call) {
            try {
                $call();
                self::fail($tool.' let a reader change a book');
            } catch (ToolCallException $e) {
                self::assertSame('Only an administrator can change books.', $e->getMessage());
            }
        }

        $this->service(EntityManagerInterface::class)->clear();
        $book = $this->odyssey();
        self::assertNull($book->getSummary());
        self::assertSame([], $book->getTags() ?? []);
    }

    private function actAsChild(): void
    {
        $user = $this->service(UserRepository::class)->findOneBy(['username' => UserFixture::CHILD_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'mcp', $user->getRoles()));
    }

    /**
     * Value at a dotted path of a decoded answer.
     */
    private function at(mixed $data, string $path): mixed
    {
        foreach (explode('.', $path) as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }
}
