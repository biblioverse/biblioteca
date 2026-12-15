<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\ThemaCode;
use App\Entity\User;
use App\Metadata\Thema\ThemaScheme;
use App\Repository\UserRepository;
use App\Service\Search\SearchCriteria;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Thema in the interface, with made-up codes (Z and 9 are not used by Thema).
 */
class ThemaClassificationTest extends WebTestCase
{
    private const array CODES = [
        ['Z', null, 'Test fiction', 'Fiction de test'],
        ['ZF', 'Z', 'Test crime', 'Crime de test'],
        ['ZFP', 'ZF', 'Test police procedural', 'Procédure policière de test'],
        ['9D', null, 'Test Europe', 'Europe de test'],
    ];

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = $this->em();
        foreach (self::CODES as [$code, $parent, $en, $fr]) {
            $em->persist(new ThemaCode($code, $parent, $en, $fr));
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
        $em->createQueryBuilder()->delete(ThemaCode::class, 't')->where('t.code IN (:codes)')->setParameter('codes', array_column(self::CODES, 0))->getQuery()->execute();
        $book = $em->find(Book::class, 1);
        if ($book instanceof Book) {
            $book->setThema([]);
            $em->flush();
        }
        $scheme = static::getContainer()->get(ThemaScheme::class);
        self::assertInstanceOf(ThemaScheme::class, $scheme);
        $scheme->reset();
        parent::tearDown();
    }

    public function testDrillingDownTheTree(): void
    {
        $criteria = new SearchCriteria();
        $criteria = $criteria->withToggledFilter('thema', 'F');
        self::assertSame(['F'], $criteria->filters['thema']);
        // A sub-code replaces its parent
        $criteria = $criteria->withToggledFilter('thema', 'FFP');
        self::assertSame(['FFP'], $criteria->filters['thema']);
        // Removing it goes back to its parent, then to nothing
        $criteria = $criteria->withToggledFilter('thema', 'FFP');
        self::assertSame(['FF'], $criteria->filters['thema']);
        self::assertArrayNotHasKey('thema', $criteria->withToggledFilter('thema', 'FF')->withToggledFilter('thema', 'F')->filters);
        self::assertSame('thema:=[`FFP`]', (new SearchCriteria('', ['thema' => ['FFP']]))->toFilterBy());
    }

    public function testAutocompleteSearchesLabelsInBothLanguages(): void
    {
        $this->client->request(Request::METHOD_GET, '/thema/autocomplete?query=policière');
        self::assertResponseIsSuccessful();
        $results = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($results);
        self::assertIsArray($results['results'] ?? null);
        self::assertContains(['value' => 'ZFP', 'text' => 'Test fiction › Test crime › Test police procedural (ZFP)'], $results['results']);
    }

    public function testTheBookFormSavesTheCodesAndTheBookPageShowsThem(): void
    {
        $book = $this->em()->find(Book::class, 1);
        self::assertInstanceOf(Book::class, $book);
        $book->setThemaString('zfp, 9D, zfp');
        $this->em()->flush();
        self::assertSame(['ZFP', '9D'], $book->getThema());

        $crawler = $this->client->request(Request::METHOD_GET, '/books/1/'.$book->getSlug());
        self::assertResponseIsSuccessful();
        $card = $crawler->filter('[data-book-thema]');
        self::assertStringContainsString('Test fiction', $card->text());
        self::assertStringContainsString('Test police procedural', $card->text());
        self::assertStringContainsString('Test Europe', $card->text());
        self::assertSame('/all?filters%5Bthema%5D%5B0%5D=ZFP', $card->filter('a:contains("Test police procedural")')->attr('href'));
        // The form offers the book's codes with their labels
        $options = json_decode((string) $crawler->filter('#book_themaString')->attr('data-symfony--ux-autocomplete--autocomplete-tom-select-options-value'), true);
        self::assertSame(['options' => [['value' => 'ZFP', 'text' => 'Test fiction › Test crime › Test police procedural (ZFP)'], ['value' => '9D', 'text' => 'Test Europe (9D)']]], $options);
    }

    public function testTheClassificationPageShowsTheCodesInUse(): void
    {
        $book = $this->em()->find(Book::class, 1);
        self::assertInstanceOf(Book::class, $book);
        $book->setThema(['ZFP', '9D']);
        $this->em()->flush();
        static::getContainer()->get(ThemaScheme::class)->reset();

        $crawler = $this->client->request(Request::METHOD_GET, '/classification');
        self::assertResponseIsSuccessful();
        $subjects = $crawler->filter('[data-classification-subjects]');
        self::assertSame('1', $subjects->filter('[data-code="ZFP"] > div span.tabular-nums')->text());
        self::assertSame('/all?filters%5Bthema%5D%5B0%5D=ZF', $subjects->filter('[data-code="ZF"] a')->first()->attr('href'));
        self::assertCount(1, $crawler->filter('[data-classification-qualifiers] [data-code="9D"]'));
        // Codes without books only appear on demand
        self::assertCount(0, $crawler->filter('[data-code="F"]'));
        self::assertGreaterThan(0, $this->client->request(Request::METHOD_GET, '/classification?all=1')->filter('[data-code="ZF"]')->count());
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
