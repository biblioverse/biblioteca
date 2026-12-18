<?php

namespace App\Tests\Service\Search;

use App\Enum\AgeCategory;
use App\Service\Search\FilterBy;
use Biblioverse\TypesenseBundle\Client\ClientInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class FilterByTypesenseTest extends KernelTestCase
{
    private const string COLLECTION = 'test_filter_by';

    private const array SERIES = [
        '1' => 'Foo',
        '2' => 'Foobar',
        '3' => 'Bar Baz',
        '4' => 'Batman (Detective Comics)',
        '5' => 'The `Quoted` saga',
        '6' => null,
    ];

    private const array AUTHORS = [
        '1' => ['Frank Herbert'],
        '2' => ['Frank Herbert', 'Brian Herbert'],
        '3' => ['Brian Herbert', 'Kevin J. Anderson'],
    ];

    private const array AGES = [
        '1' => AgeCategory::Everyone,
        '2' => AgeCategory::TenPlus,
        '3' => AgeCategory::ThirteenPlus,
        '4' => AgeCategory::Adult,
    ];

    private ClientInterface $client;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $client = self::getContainer()->get(ClientInterface::class);
        self::assertInstanceOf(ClientInterface::class, $client);
        $this->client = $client;

        $this->deleteCollection();
        $this->client->getCollections()->create([
            'name' => self::COLLECTION,
            'fields' => [
                ['name' => 'serie', 'type' => 'string', 'optional' => true, 'facet' => true],
                ['name' => 'authors', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                ['name' => 'age', 'type' => 'string', 'facet' => true],
            ],
        ]);

        $documents = [];
        foreach (self::SERIES as $id => $serie) {
            $documents[] = array_filter([
                'id' => (string) $id,
                'serie' => $serie,
                'authors' => self::AUTHORS[$id] ?? null,
                'age' => AgeCategory::getLabel(self::AGES[$id] ?? null),
            ], fn ($value) => $value !== null);
        }
        $this->client->getCollection(self::COLLECTION)->documents->import($documents);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->deleteCollection();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function serieProvider(): iterable
    {
        foreach (self::SERIES as $serie) {
            if ($serie !== null) {
                yield $serie => [$serie];
            }
        }
    }

    #[DataProvider('serieProvider')]
    public function testNotEqualExcludesOnlyTheExactSerie(string $serie): void
    {
        $result = $this->client->getCollection(self::COLLECTION)->documents->search([
            'q' => '*',
            'filter_by' => FilterBy::notEqual('serie', $serie),
        ]);

        $ids = array_map(fn (array $hit) => $hit['document']['id'], $result['hits']);
        sort($ids);

        $expected = array_map(strval(...), array_keys(array_filter(self::SERIES, fn (?string $value) => $value !== $serie)));

        self::assertSame($expected, $ids);
    }

    public function testInMatchesEachExactValue(): void
    {
        $result = $this->client->getCollection(self::COLLECTION)->documents->search([
            'q' => '*',
            'filter_by' => FilterBy::in('serie', ['Foo', 'Batman (Detective Comics)', 'The `Quoted` saga']),
        ]);

        $ids = array_map(fn (array $hit) => $hit['document']['id'], $result['hits']);
        sort($ids);

        self::assertSame(['1', '4', '5'], $ids);
    }

    public function testInMatchesAnyValueOfAnArrayField(): void
    {
        self::assertSame(['2', '3'], $this->searchIds(FilterBy::in('authors', ['Brian Herbert'])));
        self::assertSame(['1', '2', '3'], $this->searchIds(FilterBy::in('authors', ['Frank Herbert', 'Kevin J. Anderson'])));
    }

    public function testAgeCategoryAtMostExcludesTheHigherCategories(): void
    {
        self::assertSame(['1', '2', '5', '6'], $this->searchIds(FilterBy::ageCategoryAtMost(AgeCategory::TenPlus)));
        self::assertSame(['1', '2', '3', '4', '5', '6'], $this->searchIds(FilterBy::ageCategoryAtMost(AgeCategory::Adult)));
    }

    /**
     * @return list<string>
     */
    private function searchIds(string $filterBy): array
    {
        $result = $this->client->getCollection(self::COLLECTION)->documents->search(['q' => '*', 'filter_by' => $filterBy, 'per_page' => 50]);

        $ids = array_map(fn (array $hit) => $hit['document']['id'], $result['hits']);
        sort($ids);

        return $ids;
    }

    private function deleteCollection(): void
    {
        $collection = $this->client->getCollection(self::COLLECTION);
        if ($collection->exists() === true) {
            $collection->delete();
        }
    }
}
