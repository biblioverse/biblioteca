<?php

declare(strict_types=1);

namespace App\Tests\Service\Search;

use App\Ai\Communicator\CommunicatorDefiner;
use App\Entity\User;
use App\Enum\AgeCategory;
use App\Service\Search\SearchHelper;
use Biblioverse\TypesenseBundle\Mapper\MappingGeneratorInterface;
use Biblioverse\TypesenseBundle\Search\SearchCollectionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

class SearchHelperTest extends TestCase
{
    private const string TEN_PLUS = 'age:=[`enum.agecategories.notset`,`enum.agecategories.everyone`,`enum.agecategories.tenplus`]';

    /**
     * @return iterable<string, array{?AgeCategory, ?string, ?string}>
     */
    public static function filterProvider(): iterable
    {
        yield 'unrestricted user, no filter' => [null, null, null];
        yield 'unrestricted user, filter kept as is' => [null, 'tags:=`Book`', 'tags:=`Book`'];
        yield 'restricted user, no filter' => [AgeCategory::TenPlus, null, self::TEN_PLUS];
        yield 'restricted user, empty filter' => [AgeCategory::TenPlus, '', self::TEN_PLUS];
        yield 'restricted user, an OR in the filter cannot bypass the age' => [AgeCategory::TenPlus, 'tags:=`Book` || serie:=`test`', '(tags:=`Book` || serie:=`test`) && '.self::TEN_PLUS];
    }

    #[DataProvider('filterProvider')]
    public function testLimitsTheSearchToTheAgeCategoryOfTheUser(?AgeCategory $maxAgeCategory, ?string $filterBy, ?string $expected): void
    {
        $user = new User();
        $user->setMaxAgeCategory($maxAgeCategory);
        $security = self::createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        $searchHelper = new SearchHelper(
            self::createStub(SearchCollectionInterface::class),
            self::createStub(MappingGeneratorInterface::class),
            self::createStub(CommunicatorDefiner::class),
            $security,
        );

        self::assertSame($expected, $searchHelper->prepareQuery('dune', $filterBy)->query?->getFilterBy());
    }

    public function testDoesNotRestrictAnonymousSearches(): void
    {
        $searchHelper = new SearchHelper(
            self::createStub(SearchCollectionInterface::class),
            self::createStub(MappingGeneratorInterface::class),
            self::createStub(CommunicatorDefiner::class),
            self::createStub(Security::class),
        );

        self::assertSame('tags:=`Book`', $searchHelper->prepareQuery('dune', 'tags:=`Book`')->query?->getFilterBy());
    }
}
