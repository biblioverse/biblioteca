<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\TagFixture;
use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\Tag;
use App\Entity\TagKind;
use App\Entity\User;
use App\Metadata\Tags\TagCatalog;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The librarian page of the tags (made-up tags).
 */
class TagControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $book = $this->em()->find(Book::class, 1);
        self::assertInstanceOf(Book::class, $book);
        $book->setTags(['Zz Space Opera', 'Zz Science Fiction']);
        $this->em()->flush();
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $this->client->loginUser($user);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        $book = $em->find(Book::class, 1);
        if ($book instanceof Book) {
            $book->setTags(null);
        }
        $em->flush();
        $em->createQueryBuilder()->update(Tag::class, 't')->set('t.parent', 'NULL')->where('t.nameKey NOT IN (:fixtures)')->setParameter('fixtures', TagFixture::NAME_KEYS)->getQuery()->execute();
        // The fixtures' tags stay
        $em->createQueryBuilder()->delete(Tag::class, 't')->where('t.nameKey NOT IN (:fixtures)')->setParameter('fixtures', TagFixture::NAME_KEYS)->getQuery()->execute();
        $em->createQueryBuilder()->delete(TagKind::class, 'k')->where('k.name LIKE :name')->setParameter('name', 'Test %')->getQuery()->execute();
        $genre = $em->getRepository(TagKind::class)->findOneBy(['name' => 'Genre']);
        self::assertInstanceOf(TagKind::class, $genre);
        $genre->setRequired(true)->setSingle(false);
        $em->flush();
        static::getContainer()->get(TagCatalog::class)->reset();
        parent::tearDown();
    }

    public function testSortNestAndCheckTheBook(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/tags?view=unsorted&q=zz');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('[data-tag-row]'));
        $genre = $this->em()->getRepository(TagKind::class)->findOneBy(['name' => 'Genre']);
        self::assertInstanceOf(TagKind::class, $genre);

        // Science fiction becomes a genre, space opera goes under it
        $form = $crawler->filter('[data-tag-list]')->form();
        $values = [];
        foreach ($crawler->filter('[data-tag-row]')->each(static fn ($row): ?string => $row->attr('data-tag-row')) as $i => $name) {
            $values[sprintf('kind[%d]', $i)] = $name === 'Zz Science Fiction' ? (string) $genre->getId() : '';
            $values[sprintf('parent[%d]', $i)] = $name === 'Zz Space Opera' ? 'zz science fiction' : '';
        }
        $this->client->submit($form, $values);
        self::assertResponseRedirects('/librarian/tags?view=unsorted&q=zz');

        // The explorer shows the tree, the parent, its sub-tag and that a book uses the parent
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/tags?tag=zz%20science%20fiction');
        self::assertSame('Zz Science Fiction', $crawler->filter('[data-tag-name]')->text());
        self::assertStringContainsString('Genre', $crawler->filter('[data-tag-breadcrumb]')->text());
        self::assertCount(1, $crawler->filter('[data-tag-panel] [data-tag-parent]'));
        self::assertCount(1, $crawler->filter('[data-tag-panel] [data-tag-used-directly]'));
        self::assertCount(1, $crawler->filter('[data-tag-tile="Zz Space Opera"]'));
        self::assertCount(1, $crawler->filter('[data-tag-tree-kind="Genre"] [data-tag-node] [data-tag-link="Zz Space Opera"]'));
        self::assertCount(1, $crawler->filter('[data-tag-books] [data-book-card]'));
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/tags?kind='.$genre->getId());
        self::assertCount(1, $crawler->filter('[data-tag-tile="Zz Science Fiction"]'));
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/tags');
        self::assertStringContainsString('Zz Science Fiction', $crawler->filter('[data-tag-parents-used]')->text());
        $crawler = $this->client->request(Request::METHOD_GET, '/books/1/'.$this->book()->getSlug());
        self::assertSame(['parent'], $crawler->filter('[data-book-tag-issues] [data-tag-issue]')->each(static fn ($issue): ?string => $issue->attr('data-tag-issue')));
        self::assertStringContainsString('Genre', $crawler->filter('[data-book-tags]')->text());

        // A new sub-tag, from the parent's page
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/tags?tag=Zz%20Science%20Fiction');
        $this->client->submit($crawler->filter('[data-tag-add-subtag]')->form(['newTag' => 'zz cyberpunk']));
        self::assertResponseRedirects('/librarian/tags?tag=Zz%20Science%20Fiction');
        $catalog = static::getContainer()->get(TagCatalog::class);
        $catalog->reset();
        self::assertSame(['Zz Science Fiction'], $catalog->ancestors('Zz Cyberpunk'));
        self::assertSame($genre->getId(), $catalog->kindOf('Zz Cyberpunk'));

        // Renamed on the books, it keeps its kind and sub-tags
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/tags?tag=Zz%20Science%20Fiction');
        $this->client->submit($crawler->filter('[data-tag-rename]')->form(['into' => 'zz sci-fi']));
        self::assertResponseRedirects('/librarian/tags?tag=Zz%20Sci-Fi');
        self::assertSame(['Zz Space Opera', 'Zz Sci-Fi'], $this->book()->getTags());
        $catalog = static::getContainer()->get(TagCatalog::class);
        $catalog->reset();
        self::assertSame(['Zz Sci-Fi'], $catalog->ancestors('Zz Space Opera'));
        self::assertSame($genre->getId(), $catalog->kindOf('Zz Sci-Fi'));

        // Forgetting the parent moves the sub-tags up
        $this->client->request(Request::METHOD_POST, '/librarian/tags/forget', ['_token' => $this->token(), 'forget' => 'Zz Sci-Fi', 'back' => 'Zz Sci-Fi']);
        self::assertResponseRedirects('/librarian/tags?tag=Zz%20Sci-Fi');
        $catalog = static::getContainer()->get(TagCatalog::class);
        $catalog->reset();
        self::assertSame([], $catalog->ancestors('Zz Space Opera'));
    }

    public function testDeleteATag(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/tags?view=unsorted&q=zz');
        self::assertCount(1, $crawler->filter('[data-tag-delete="Zz Space Opera"]'));
        // The button sends the list to the delete action
        $this->client->submit($crawler->filter('[data-tag-delete="Zz Space Opera"]')->form());
        self::assertResponseRedirects('/librarian/tags?view=unsorted&q=zz');

        self::assertSame(['Zz Science Fiction'], $this->book()->getTags());
        $crawler = $this->client->followRedirect();
        self::assertCount(0, $crawler->filter('[data-tag-row="Zz Space Opera"]'));
    }

    public function testDeleteAnOpenTag(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/tags?tag=Zz%20Science%20Fiction');
        $this->client->submit($crawler->filter('[data-tag-delete="Zz Science Fiction"]')->form());
        self::assertResponseRedirects('/librarian/tags');
        self::assertSame(['Zz Space Opera'], $this->book()->getTags());
    }

    public function testKindRulesAskForAReindex(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/tags');
        self::assertCount(0, $crawler->filter('[data-tags-reindex-needed]'));
        $form = $crawler->filter('[data-tag-kinds] form')->form(['newKindName' => 'Test Mood', 'newKindSingle' => '1']);
        $this->client->submit($form);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Test Mood', $crawler->filter('[data-tag-tree]')->text());
        self::assertCount(1, $crawler->filter('[data-tags-reindex-needed]'));

        $token = $crawler->filter('[data-tags-reindex-needed]')->attr('data-tags-reindex-token-value');
        $after = 0;
        do {
            $this->client->request(Request::METHOD_POST, '/librarian/tags/reindex', ['_token' => $token, 'after' => $after]);
            $result = json_decode((string) $this->client->getResponse()->getContent(), true);
            self::assertIsArray($result);
            $after = $result['next'];
        } while ($after !== null);
        self::assertCount(0, $this->client->request(Request::METHOD_GET, '/librarian/tags')->filter('[data-tags-reindex-needed]'));
    }

    public function testForgedRequestsAreRefused(): void
    {
        foreach (['/librarian/tags/save', '/librarian/tags/forget', '/librarian/tags/kinds', '/librarian/tags/reindex', '/librarian/tags/rename'] as $url) {
            $this->client->request(Request::METHOD_POST, $url, ['_token' => 'forged']);
            self::assertResponseStatusCodeSame(403);
        }
    }

    private function token(): string
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/tags');

        return (string) $crawler->filter('[data-tag-kinds] input[name=_token]')->attr('value');
    }

    private function book(): Book
    {
        $this->em()->clear();
        $book = $this->em()->find(Book::class, 1);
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
