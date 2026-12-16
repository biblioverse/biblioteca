<?php

declare(strict_types=1);

namespace App\Tests\Controller;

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
        $em->createQueryBuilder()->update(Tag::class, 't')->set('t.parent', 'NULL')->getQuery()->execute();
        $em->createQueryBuilder()->delete(Tag::class, 't')->getQuery()->execute();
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
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/tags?q=zz');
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
        self::assertResponseRedirects('/librarian/tags?q=zz');

        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/tags?view='.$genre->getId().'&q=zz');
        self::assertSame(['Zz Science Fiction', 'Zz Space Opera'], $crawler->filter('[data-tag-row]')->each(static fn ($row): ?string => $row->attr('data-tag-row')));
        self::assertCount(1, $crawler->filter('[data-tag-row="Zz Science Fiction"] [data-tag-parent]'));
        // The book uses the parent: it is flagged, on the page and on the book
        self::assertCount(1, $crawler->filter('[data-tag-row="Zz Science Fiction"] [data-tag-used-directly]'));
        $crawler = $this->client->request(Request::METHOD_GET, '/books/1/'.$this->book()->getSlug());
        self::assertSame(['parent'], $crawler->filter('[data-book-tag-issues] [data-tag-issue]')->each(static fn ($issue): ?string => $issue->attr('data-tag-issue')));
        self::assertStringContainsString('Genre', $crawler->filter('[data-book-tags]')->text());

        // Forgetting the parent moves the sub-tag up
        $this->client->request(Request::METHOD_POST, '/librarian/tags/forget', ['_token' => $this->token(), 'forget' => 'Zz Science Fiction', 'view' => (string) $genre->getId()]);
        self::assertResponseRedirects();
        static::getContainer()->get(TagCatalog::class)->reset();
        self::assertSame([], static::getContainer()->get(TagCatalog::class)->ancestors('Zz Space Opera'));
    }

    public function testKindRulesAskForAReindex(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/tags');
        self::assertCount(0, $crawler->filter('[data-tags-reindex-needed]'));
        $form = $crawler->filter('[data-tag-kinds] form')->form(['newKindName' => 'Test Mood', 'newKindSingle' => '1']);
        $this->client->submit($form);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Test Mood', $crawler->filter('[data-tag-views]')->text());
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
        foreach (['/librarian/tags/save', '/librarian/tags/forget', '/librarian/tags/kinds', '/librarian/tags/reindex'] as $url) {
            $this->client->request(Request::METHOD_POST, $url, ['_token' => 'forged']);
            self::assertResponseStatusCodeSame(403);
        }
    }

    private function token(): string
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/tags');

        return (string) $crawler->filter('[data-tag-list] input[name=_token]')->attr('value');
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
