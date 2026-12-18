<?php

namespace App\Tests\Ai\Prompt;

use App\Ai\Prompt\SearchHintPrompt;
use Biblioverse\TypesenseBundle\Client\ClientInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class SearchHintPromptTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function filterExampleProvider(): iterable
    {
        $prompt = (new SearchHintPrompt())->getTypesenseNaturalLanguagePrompt([], [], []);
        preg_match_all('/^\s*- (?:[A-Z][a-z]+: )?(?<filter>\S+:.+?)(?: returns .*)?$/m', $prompt, $matches);

        foreach (array_unique($matches['filter']) as $filter) {
            yield $filter => [$filter];
        }
    }

    public function testPromptContainsFilterExamples(): void
    {
        self::assertGreaterThanOrEqual(14, iterator_count(self::filterExampleProvider()));
    }

    #[DataProvider('filterExampleProvider')]
    public function testFilterExampleIsValidTypesenseSyntax(string $filter): void
    {
        self::bootKernel();
        $client = self::getContainer()->get(ClientInterface::class);
        self::assertInstanceOf(ClientInterface::class, $client);

        $result = $client->getCollection('books')->documents->search([
            'q' => '*',
            'filter_by' => $filter,
            'per_page' => 0,
        ]);

        self::assertArrayHasKey('found', $result);
    }
}
