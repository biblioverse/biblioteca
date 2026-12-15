<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\ThemaCode;
use App\Entity\User;
use App\Metadata\Thema\ThemaScheme;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Librarians classify books (made-up codes: Z and 9 are not used by Thema).
 */
class ThemaBooksTest extends WebTestCase
{
    private const string SERIE = 'Thema Books Test Serie';

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = $this->em();
        $em->persist(new ThemaCode('Z', null, 'Test fiction', 'Fiction de test'));
        $em->persist(new ThemaCode('ZF', 'Z', 'Test crime', 'Crime de test'));
        $em->persist(new ThemaCode('9D', null, 'Test Europe', 'Europe de test'));
        foreach ([1, 2, 3] as $i) {
            $book = new Book();
            $book->setTitle('thema-books-test '.$i);
            $book->setAuthors(['Classifier']);
            $book->setSerie(self::SERIE);
            $book->setSerieIndex($i);
            $book->setExtension('epub');
            $book->setBookPath('');
            $book->setBookFilename('thema-books-'.$i.'.epub');
            $book->setChecksum(md5(uniqid('', true)));
            $book->setThema($i === 1 ? ['ZF', '9D'] : []);
            $em->persist($book);
        }
        $em->flush();
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $this->client->loginUser($user);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ($em->getRepository(Book::class)->findBy(['serie' => self::SERIE]) as $book) {
            $em->remove($book);
        }
        $em->flush();
        $em->createQueryBuilder()->delete(ThemaCode::class, 't')->where('t.code IN (:codes)')->setParameter('codes', ['Z', 'ZF', '9D'])->getQuery()->execute();
        static::getContainer()->get(ThemaScheme::class)->reset();
        parent::tearDown();
    }

    public function testClassifyABookAndItsSeries(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/thema?q=thema-books-test');
        self::assertResponseIsSuccessful();
        // Only the unclassified books, with the codes of their series suggested
        self::assertCount(2, $crawler->filter('[data-thema-book]'));
        $row = $crawler->filter('[data-thema-book="'.$this->book(2)->getId().'"]');
        self::assertSame(['ZF', '9D'], $row->filter('[data-thema-suggestions] button')->each(static fn ($button): ?string => $button->attr('data-thema-book-value-param')));
        self::assertCount(1, $row->filter('[data-thema-serie]'));

        // An unknown code is dropped, subjects come first, and the rest of the series gets the codes
        $this->client->submit($row->filter('form')->form(['codes' => '9d,zf,NOPE', 'serie' => '1']));
        self::assertResponseRedirects('/librarian/thema?q=thema-books-test');
        self::assertSame(['ZF', '9D'], $this->book(2)->getThema());
        self::assertSame(['ZF', '9D'], $this->book(3)->getThema());

        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/thema?q=thema-books-test');
        self::assertCount(0, $crawler->filter('[data-thema-book]'));
        self::assertCount(3, $this->client->request(Request::METHOD_GET, '/librarian/thema?q=thema-books-test&all=1')->filter('[data-thema-book]'));
    }

    public function testForgedRequestsAreRefused(): void
    {
        $this->client->request(Request::METHOD_POST, '/librarian/thema/books/'.$this->book(2)->getId(), ['_token' => 'forged', 'codes' => 'ZF']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request(Request::METHOD_POST, '/librarian/thema/import', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
    }

    private function book(int $i): Book
    {
        $this->em()->clear();
        $book = $this->em()->getRepository(Book::class)->findOneBy(['title' => 'thema-books-test '.$i]);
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
