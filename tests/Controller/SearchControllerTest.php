<?php

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserInterface;

class SearchControllerTest extends WebTestCase
{
    private ?KernelBrowser $client = null;

    private function createLoggedInClient(): KernelBrowser
    {
        $client = static::createClient();
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(UserInterface::class, $user);
        $client->loginUser($user);

        return $client;
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<string, mixed>
     */
    private function palette(array $parameters): array
    {
        $client = $this->client ??= $this->createLoggedInClient();
        $client->request(Request::METHOD_GET, '/search/palette', $parameters);
        self::assertResponseIsSuccessful();

        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($data);

        /* @var array<string, mixed> $data */
        return $data;
    }

    public function testTextSearch(): void
    {
        $data = $this->palette(['query' => 'homer']);

        self::assertSame(1, $data['found']);
        self::assertFalse($data['hasMore']);
        self::assertIsArray($data['items']);
        self::assertCount(1, $data['items']);
        self::assertIsString($data['items'][0]);
        self::assertStringContainsString('The Odyssey', $data['items'][0]);
        self::assertStringContainsString('<mark>Homer</mark>', $data['items'][0]);
        self::assertSame('/all?query=homer', $data['allUrl']);
        self::assertIsArray($data['facets']);
        self::assertNotEmpty($data['facets']);
    }

    public function testAuthorsAndSeries(): void
    {
        $data = $this->palette(['query' => 'dickens']);

        self::assertIsArray($data['groups']);
        self::assertIsArray($data['groups'][0]);
        self::assertSame('authors', $data['groups'][0]['type'] ?? null);
        self::assertIsArray($data['groups'][0]['items']);
        self::assertIsString($data['groups'][0]['items'][0]);
        self::assertStringContainsString('Charles <mark>Dickens</mark>', $data['groups'][0]['items'][0]);
        self::assertStringContainsString('data-filter-field="authors"', $data['groups'][0]['items'][0]);
        self::assertStringContainsString('3 books', $data['groups'][0]['items'][0]);

        // Only on the first page
        self::assertSame([], $this->palette(['query' => 'dickens', 'page' => 2])['groups']);
    }

    public function testFlagFilters(): void
    {
        $all = $this->palette([]);
        $missingSummary = $this->palette(['filters' => ['attention' => ['missing_summary']]]);
        self::assertIsInt($missingSummary['found']);
        self::assertGreaterThan(0, $missingSummary['found']);
        self::assertLessThanOrEqual($all['found'], $missingSummary['found']);

        self::assertIsArray($all['facets']);
        $fields = array_column($all['facets'], 'field');
        self::assertContains('status', $fields);
        self::assertNotContains('attention', $fields, 'Offered on the page of the librarians');
    }

    public function testFiltersAndPagination(): void
    {
        $data = $this->palette(['filters' => ['serie' => ['test']]]);
        self::assertSame(3, $data['found']);

        $data = $this->palette(['page' => 2]);
        self::assertIsInt($data['found']);
        self::assertGreaterThan(20, $data['found']);
        self::assertIsArray($data['items']);
        self::assertCount($data['found'] - 20, $data['items']);
    }

    public function testResultsPageAcceptsLegacyFilters(): void
    {
        $client = $this->createLoggedInClient();
        $client->request(Request::METHOD_GET, '/all', ['filterQuery' => 'authors:=`Homer` ']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#search-results-count', '1 result');
        self::assertSelectorExists('.search-palette');
    }
}
