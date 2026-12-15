<?php

namespace App\Tests\Mcp;

use App\DataFixtures\UserFixture;
use App\Entity\AuthorAlias;
use App\Entity\Book;
use App\Entity\ThemaCode;
use App\Entity\User;
use App\Mcp\Tool\ClassifyBooksTool;
use App\Mcp\Tool\FindThemaCodesTool;
use App\Mcp\Tool\GetBookTool;
use App\Mcp\Tool\GetThemaOutlineTool;
use App\Mcp\Tool\ListAuthorsTool;
use App\Mcp\Tool\ListBooksNeedingWorkTool;
use App\Mcp\Tool\ListSeriesTool;
use App\Mcp\Tool\ListTagsTool;
use App\Mcp\Tool\ListUnclassifiedBooksTool;
use App\Mcp\Tool\MergeAuthorsTool;
use App\Mcp\Tool\MergeSeriesTool;
use App\Mcp\Tool\MergeTagsTool;
use App\Mcp\Tool\RemoveTagsTool;
use App\Mcp\Tool\SearchBooksTool;
use App\Mcp\Tool\SetThemaTool;
use App\Mcp\Tool\UpdateMetadataTool;
use App\Mcp\Tool\UpdateSummaryTool;
use App\Mcp\Tool\UpdateTagsTool;
use App\Metadata\Authors\AuthorAliases;
use App\Metadata\Thema\ThemaScheme;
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
        $em = $this->service(EntityManagerInterface::class);
        $em->flush();
        // Merges remember the spellings they replace: forget them, the next tests merge again
        $em->createQueryBuilder()->delete(AuthorAlias::class, 'a')->getQuery()->execute();
        $this->service(AuthorAliases::class)->reset();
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
    }

    public function testUpdateSummary(): void
    {
        $tool = $this->service(UpdateSummaryTool::class);
        $id = (int) $this->odyssey()->getId();

        foreach ([
            '' => 'empty',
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
    }

    public function testThemaCodes(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        // Made-up codes: Z is not used by Thema
        $em->persist(new ThemaCode('Z', null, 'Test fiction', 'Fiction de test', 'Use for test books'));
        $em->persist(new ThemaCode('ZF', 'Z', 'Test crime', 'Crime de test'));
        $em->persist(new ThemaCode('9D', null, 'Test Europe', 'Europe de test'));
        $em->flush();
        $this->service(ThemaScheme::class)->reset();

        try {
            $found = ($this->service(FindThemaCodesTool::class))('test crime');
            self::assertIsArray($found['codes']);
            self::assertContains(['code' => 'ZF', 'heading' => 'Test crime', 'path' => 'Test fiction > Test crime', 'notes' => '', 'has_children' => false], $found['codes']);
            $children = ($this->service(FindThemaCodesTool::class))(parent: 'z');
            self::assertIsArray($children['codes']);
            self::assertSame(['ZF'], array_column($children['codes'], 'code'));

            $id = (int) $this->odyssey()->getId();
            $result = ($this->service(SetThemaTool::class))($id, ['9d', 'zf']);
            self::assertSame([['code' => 'ZF', 'heading' => 'Test crime'], ['code' => '9D', 'heading' => 'Test Europe']], $result['thema']);
            self::assertSame(['ZF', '9D'], $this->odyssey()->getThema());
            $book = ($this->service(GetBookTool::class))($id);
            self::assertIsArray($book['thema']);
            self::assertSame(['code' => 'ZF', 'heading' => 'Test crime'], $book['thema'][0]);

            try {
                ($this->service(SetThemaTool::class))($id, ['ZF', 'NOPE']);
                self::fail('Unknown codes are refused');
            } catch (ToolCallException $e) {
                self::assertStringContainsString('NOPE', $e->getMessage());
            }
            $outline = ($this->service(GetThemaOutlineTool::class))();
            self::assertIsString($outline['outline']);
            self::assertStringContainsString("Z Test fiction\n  ZF Test crime", $outline['outline']);
            $branch = ($this->service(GetThemaOutlineTool::class))('z', 1);
            self::assertSame('ZF Test crime', $branch['outline']);

            $this->odyssey()->setThema([]);
            $em->flush();
            $unclassified = ($this->service(ListUnclassifiedBooksTool::class))(limit: 50, includeVerified: true);
            self::assertIsArray($unclassified['books']);
            self::assertContains($id, array_column($unclassified['books'], 'id'));
            $classified = ($this->service(ClassifyBooksTool::class))([
                ['book_id' => $id, 'codes' => ['9d', 'zf']],
                ['book_id' => $id, 'codes' => ['9D']],
                ['book_id' => 999999, 'codes' => ['ZF']],
            ]);
            self::assertSame([['book_id' => $id, 'title' => 'The Odyssey', 'codes' => ['ZF', '9D']]], $classified['classified']);
            self::assertIsArray($classified['refused']);
            self::assertSame([$id, 999999], array_column($classified['refused'], 'book_id'));
            $em->clear();
            self::assertSame(['ZF', '9D'], $this->odyssey()->getThema());
            $unclassified = ($this->service(ListUnclassifiedBooksTool::class))(limit: 50, includeVerified: true);
            self::assertIsArray($unclassified['books']);
            self::assertNotContains($id, array_column($unclassified['books'], 'id'));

            $this->expectException(ToolCallException::class);
            ($this->service(SetThemaTool::class))($id, ['9D']);
        } finally {
            $this->odyssey()->setThema([]);
            $em->createQueryBuilder()->delete(ThemaCode::class, 't')->where('t.code IN (:codes)')->setParameter('codes', ['Z', 'ZF', '9D'])->getQuery()->execute();
            $em->flush();
            $this->service(ThemaScheme::class)->reset();
        }
    }

    public function testUpdateTagsAndMetadata(): void
    {
        $id = (int) $this->odyssey()->getId();

        $result = ($this->service(UpdateTagsTool::class))($id, ['book', '#Epic poetry.', 'Homer', 'The Odyssey', '  ']);
        self::assertSame(['Book', 'Epic Poetry'], $result['tags']);

        $result = ($this->service(UpdateMetadataTool::class))($id, authors: ['Homère', ' '], serie: 'Greek epics', serieIndex: 2.0);
        self::assertSame(['Homère'], $result['authors']);
        self::assertSame('Greek epics', $result['serie']);
        self::assertEqualsWithDelta(2.0, $result['serie_index'], 0.001);

        ($this->service(UpdateMetadataTool::class))($id, serie: '');
        self::assertNull($this->odyssey()->getSerie());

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

    public function testLibraryWideChangesAreForAdmins(): void
    {
        $user = $this->service(UserRepository::class)->findOneBy(['username' => UserFixture::CHILD_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'mcp', $user->getRoles()));

        $this->expectExceptionMessage('Only an administrator');
        ($this->service(MergeTagsTool::class))(['a'], 'b', dryRun: true);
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
