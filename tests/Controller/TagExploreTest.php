<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\TagFixture;
use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\Tag;
use App\Entity\TagKind;
use App\Entity\User;
use App\Enum\ReadStatus;
use App\Metadata\Tags\TagCatalog;
use App\Metadata\Tags\TagEditor;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The readers' tags page (/groups/tags), with made-up tags.
 */
class TagExploreTest extends WebTestCase
{
    private KernelBrowser $client;

    /** @var array<int, ?array<string>> the fixtures' tags, put back after the test */
    private array $original = [];

    /** @var array{list<string>, ?int} the child's rule in the fixtures */
    private array $childRule = [[], null];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = $this->em();
        $child = $em->getRepository(User::class)->findOneBy(['username' => UserFixture::CHILD_USERNAME]);
        self::assertInstanceOf(User::class, $child);
        $this->childRule = [$child->getAllowedTags(), $child->getAllowedWithoutKind()];
        foreach ([1, 2, 3] as $id) {
            $this->original[$id] = $this->book($id)->getTags();
        }
        $this->book(1)->setTags(['Zz Urban Fantasy', 'Zz Misc']);
        $this->book(2)->setTags(['Zz High Fantasy']);
        $this->book(3)->setTags(['Zz High Fantasy']);
        $em->flush();
        $genre = $em->getRepository(TagKind::class)->findOneBy(['name' => 'Genre']);
        self::assertInstanceOf(TagKind::class, $genre);
        $editor = static::getContainer()->get(TagEditor::class);
        $editor->assign('Zz Fantasy', $genre, null);
        $editor->assign('Zz Urban Fantasy', null, 'Zz Fantasy');
        $editor->assign('Zz High Fantasy', null, 'Zz Fantasy');
        // Known to the catalog, used by no book: readers do not see it
        $editor->assign('Zz Grimdark', null, 'Zz Fantasy');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ([1, 2, 3] as $id) {
            $this->book($id)->setTags($this->original[$id]);
        }
        $em->createQueryBuilder()->delete(BookInteraction::class, 'i')->getQuery()->execute();
        $child = $em->getRepository(User::class)->findOneBy(['username' => UserFixture::CHILD_USERNAME]);
        $child?->setAllowedTags($this->childRule[0])->setAllowedWithoutKind($this->childRule[1]);
        $em->flush();
        $em->createQueryBuilder()->update(Tag::class, 't')->set('t.parent', 'NULL')->where('t.nameKey NOT IN (:fixtures)')->setParameter('fixtures', TagFixture::NAME_KEYS)->getQuery()->execute();
        // The fixtures' tags stay
        $em->createQueryBuilder()->delete(Tag::class, 't')->where('t.nameKey NOT IN (:fixtures)')->setParameter('fixtures', TagFixture::NAME_KEYS)->getQuery()->execute();
        static::getContainer()->get(TagCatalog::class)->reset();
        // Books are not indexed on save in tests: put their tags back in the index
        static::getContainer()->get(TagEditor::class)->reindexAll(0, 1000);
        parent::tearDown();
    }

    public function testExploreKindsTagsAndProgress(): void
    {
        $user = $this->login(UserFixture::USER_USERNAME);
        $interaction = (new BookInteraction())->setUser($user)->setBook($this->book(1))->setReadStatus(ReadStatus::Finished);
        $this->em()->persist($interaction);
        $this->em()->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/groups/tags');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-tag-tree-kind="Genre"] [data-tag-link="Zz Fantasy"]'));
        self::assertCount(0, $crawler->filter('[data-tag-link="Zz Grimdark"]'));
        self::assertCount(1, $crawler->filter('[data-tag-section="Genre"] [data-tag-tile="Zz Fantasy"]'));
        self::assertCount(1, $crawler->filter('[data-tag-section="other"] [data-tag-chip="Zz Misc"]'));

        $crawler = $this->client->request(Request::METHOD_GET, '/groups/tags?tag=zz%20fantasy');
        self::assertSame('Zz Fantasy', $crawler->filter('[data-tag-name]')->text());
        self::assertSame(['Zz High Fantasy', 'Zz Urban Fantasy'], $crawler->filter('[data-tag-tiles] [data-tag-tile]')->each(static fn ($tile): ?string => $tile->attr('data-tag-tile')));
        self::assertStringContainsString('1 of 3 read', $crawler->filter('[data-tag-progress]')->text());
        self::assertCount(3, $crawler->filter('[data-tag-books] [data-book-card]'));
        self::assertCount(1, $crawler->filter('[data-tag-organize-link]'));

        // The old letter pages lead here
        $this->client->request(Request::METHOD_GET, '/groups/tags/b');
        self::assertResponseRedirects('/groups/tags');
    }

    public function testReadersOnlySeeTheBooksTheyMayRead(): void
    {
        $this->login(UserFixture::CHILD_USERNAME)->setAllowedTags(['Zz Urban Fantasy'])->setAllowedWithoutKind(null);
        $this->em()->flush();
        $crawler = $this->client->request(Request::METHOD_GET, '/groups/tags?tag=Zz%20Fantasy');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-tag-books] [data-book-card]'));
        self::assertCount(0, $crawler->filter('[data-tag-link="Zz High Fantasy"]'));
        self::assertCount(0, $crawler->filter('[data-tag-organize-link]'));
    }

    private function login(string $username): User
    {
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);
        $this->client->loginUser($user);

        return $user;
    }

    private function book(int $id): Book
    {
        $book = $this->em()->find(Book::class, $id);
        self::assertInstanceOf(Book::class, $book);

        return $book;
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
