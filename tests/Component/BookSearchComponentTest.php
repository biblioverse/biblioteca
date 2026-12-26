<?php

namespace App\Tests\Component;

use App\DataFixtures\UserFixture;
use App\Entity\Shelf;
use App\Entity\User;
use App\Repository\ShelfRepository;
use App\Repository\UserRepository;
use App\Twig\Components\BookSearch;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

class BookSearchComponentTest extends KernelTestCase
{
    use InteractsWithLiveComponents;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
    }

    private function createComponent(string $username = UserFixture::USER_USERNAME): TestLiveComponent
    {
        $testComponent = $this->createLiveComponent(name: BookSearch::class);

        $userRepository = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $userRepository);
        $user = $userRepository->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $testComponent->actingAs($user);
    }

    /**
     * @phpstan-impure
     *
     * @return array<string, list<string>>
     */
    private function getFilters(TestLiveComponent $testComponent): array
    {
        $component = $testComponent->component();
        self::assertInstanceOf(BookSearch::class, $component);

        return $component->filters;
    }

    public function testTextSearch(): void
    {
        $testComponent = $this->createComponent();
        self::assertStringContainsString('results', $testComponent->render()->toString());

        $testComponent->set('query', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
        self::assertStringContainsString('0 results', $testComponent->render()->toString());

        $testComponent->set('query', 'homer');
        self::assertStringContainsString('1 result', $testComponent->render()->toString());
        self::assertStringContainsString('Best match', $testComponent->render()->toString());

        // The state is exposed for the search palette
        self::assertStringContainsString('data-search-state-state-value="{&quot;query&quot;:&quot;homer&quot;', $testComponent->render()->toString());
    }

    public function testBulkEditionIsForAdministrators(): void
    {
        $html = $this->createComponent()->render()->toString();
        self::assertStringContainsString('InlineEditMultiple', $html);
        self::assertStringContainsString('data-live-action-param="save"', $html);

        // Readers still save their search as a shelf
        $html = $this->createComponent(UserFixture::CHILD_USERNAME)->render()->toString();
        self::assertStringNotContainsString('InlineEditMultiple', $html);
        self::assertStringContainsString('data-live-action-param="save"', $html);
    }

    public function testFacetFilters(): void
    {
        $testComponent = $this->createComponent();

        $testComponent->call('toggleFilter', ['field' => 'authors', 'value' => 'Homer']);
        self::assertSame(['authors' => ['Homer']], $this->getFilters($testComponent));
        $html = $testComponent->render()->toString();
        self::assertStringContainsString('1 result', $html);
        self::assertStringContainsString('data-search-chip', $html);

        // Values of the same facet are OR-ed
        $testComponent->call('toggleFilter', ['field' => 'authors', 'value' => 'Bram Stoker']);
        self::assertStringContainsString('2 results', $testComponent->render()->toString());

        // Clicking a value again removes it
        $testComponent->call('toggleFilter', ['field' => 'authors', 'value' => 'Bram Stoker']);
        self::assertSame(['authors' => ['Homer']], $this->getFilters($testComponent));

        // Unknown fields are ignored
        $testComponent->call('toggleFilter', ['field' => 'title', 'value' => 'x']);
        self::assertSame(['authors' => ['Homer']], $this->getFilters($testComponent));

        $testComponent->call('clearFilters');
        self::assertSame([], $this->getFilters($testComponent));
    }

    public function testStatusAndAuthorGroups(): void
    {
        $testComponent = $this->createComponent();
        $html = $testComponent->render()->toString();
        self::assertStringContainsString('Unread', $html);
        self::assertStringContainsString('Favorites', $html);

        $testComponent->call('toggleFilter', ['field' => 'status', 'value' => 'unread']);
        $testComponent->call('toggleFilter', ['field' => 'status', 'value' => 'read']);
        self::assertSame(['status' => ['read']], $this->getFilters($testComponent));
        self::assertStringContainsString('Reading status:', $testComponent->render()->toString());
        $testComponent->call('clearFilters');

        // Authors and series matching the query are shown above the books
        $testComponent->set('query', 'dickens');
        $html = $testComponent->render()->toString();
        self::assertStringContainsString('data-search-group-card', $html);
        self::assertStringContainsString('Charles <mark>Dickens</mark>', $html);
    }

    public function testSaveAsDynamicShelf(): void
    {
        $testComponent = $this->createComponent();
        $testComponent->call('toggleFilter', ['field' => 'authors', 'value' => 'Homer']);
        $testComponent->set('shelfname', 'test-dynamic-homer');
        $testComponent->call('save');

        $shelf = static::getContainer()->get(ShelfRepository::class)->findOneBy(['name' => 'test-dynamic-homer']);
        self::assertInstanceOf(Shelf::class, $shelf);
        try {
            self::assertTrue($shelf->isDynamic());
            self::assertSame('authors:=[`Homer`]', $shelf->getQueryFilter());
        } finally {
            $entityManager = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
            $entityManager->remove($shelf);
            $entityManager->flush();
        }
    }
}
