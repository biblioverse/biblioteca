<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\ThemaCode;
use App\Entity\ThemaTagMapping;
use App\Entity\User;
use App\Metadata\Thema\ThemaScheme;
use App\Metadata\Thema\ThemaTagMappings;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tags mapped to Thema codes (made-up codes: Z is not used by Thema).
 */
class ThemaMappingTest extends WebTestCase
{
    private const string TAG = 'Mapping Test Crime';

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = $this->em();
        $em->persist(new ThemaCode('Z', null, 'Test fiction', 'Fiction de test'));
        $em->persist(new ThemaCode('ZF', 'Z', 'Test crime', 'Crime de test'));
        foreach ([1, 2, 3] as $i) {
            $book = new Book();
            $book->setTitle('thema-mapping-test '.$i);
            $book->setAuthors(['Mapper']);
            $book->setExtension('epub');
            $book->setBookPath('');
            $book->setBookFilename('thema-mapping-'.$i.'.epub');
            $book->setChecksum(md5(uniqid('', true)));
            $book->setTags($i < 3 ? [self::TAG, 'Other'] : ['Other']);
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
        foreach ($em->getRepository(Book::class)->findAll() as $book) {
            if (str_starts_with($book->getTitle(), 'thema-mapping-test')) {
                $em->remove($book);
            }
        }
        foreach ($em->getRepository(ThemaTagMapping::class)->findAll() as $mapping) {
            $em->remove($mapping);
        }
        $em->flush();
        $em->createQueryBuilder()->delete(ThemaCode::class, 't')->where('t.code IN (:codes)')->setParameter('codes', ['Z', 'ZF'])->getQuery()->execute();
        foreach ([ThemaScheme::class, ThemaTagMappings::class] as $service) {
            $instance = static::getContainer()->get($service);
            if ($instance instanceof ThemaScheme || $instance instanceof ThemaTagMappings) {
                $instance->reset();
            }
        }
        parent::tearDown();
    }

    public function testMapApplyAndRemember(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/thema?q=mapping test');
        self::assertResponseIsSuccessful();
        $row = $crawler->filter('[data-thema-row="'.self::TAG.'"]');
        self::assertCount(1, $row);

        // Save the mapping (an unknown code is dropped), then apply it
        $form = $row->filter('form')->form(['codes' => 'zf,NOPE', 'removeTag' => '1']);
        $this->client->submit($form);
        self::assertResponseRedirects();
        $token = $form->getValues()['_token'];

        $this->client->request(Request::METHOD_POST, '/librarian/thema/apply', ['_token' => $token, 'tag' => self::TAG]);
        self::assertResponseIsSuccessful();
        self::assertSame(['changed' => 2, 'remaining' => 0], json_decode((string) $this->client->getResponse()->getContent(), true));
        self::assertSame([['ZF'], ['Other']], [$this->book(1)->getThema(), $this->book(1)->getTags()]);
        self::assertSame([], $this->book(3)->getThema());

        // A book given the tag later gets the code; so does a new book
        $book = $this->book(3);
        $book->setTags(['Other', self::TAG]);
        $this->em()->flush();
        self::assertSame([['ZF'], ['Other']], [$this->book(3)->getThema(), $this->book(3)->getTags()]);

        $new = new Book();
        $new->setTitle('thema-mapping-test 4');
        $new->setAuthors(['Mapper']);
        $new->setExtension('epub');
        $new->setBookPath('');
        $new->setBookFilename('thema-mapping-4.epub');
        $new->setChecksum(md5(uniqid('', true)));
        $new->setTags([strtolower(self::TAG)]);
        $this->em()->persist($new);
        $this->em()->flush();
        self::assertSame(['ZF'], $new->getThema());
    }

    public function testForgedRequestsAreRefused(): void
    {
        $this->client->request(Request::METHOD_POST, '/librarian/thema/apply', ['_token' => 'forged', 'tag' => self::TAG]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request(Request::METHOD_POST, '/librarian/thema/import', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
    }

    private function book(int $i): Book
    {
        $this->em()->clear();
        $book = $this->em()->getRepository(Book::class)->findOneBy(['title' => 'thema-mapping-test '.$i]);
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
