<?php

declare(strict_types=1);

namespace App\Tests\Metadata\Tags;

use App\DataFixtures\TagFixture;
use App\Entity\Book;
use App\Entity\Tag;
use App\Entity\TagKind;
use App\Metadata\BookListMerger;
use App\Metadata\Tags\TagCatalog;
use App\Metadata\Tags\TagEditor;
use App\Repository\BookRepository;
use App\Service\Search\SearchCriteria;
use App\Service\Search\SearchHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Tag kinds and nesting, with made-up tags.
 */
class TagCatalogTest extends KernelTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $em->clear();
        foreach (['The Odyssey', 'Dracula'] as $title) {
            $book = $this->book($title);
            $book->setTags(null);
        }
        $em->flush();
        $em->createQueryBuilder()->update(Tag::class, 't')->set('t.parent', 'NULL')->where('t.nameKey NOT IN (:fixtures)')->setParameter('fixtures', TagFixture::NAME_KEYS)->getQuery()->execute();
        // The fixtures' tags stay
        $em->createQueryBuilder()->delete(Tag::class, 't')->where('t.nameKey NOT IN (:fixtures)')->setParameter('fixtures', TagFixture::NAME_KEYS)->getQuery()->execute();
        $em->createQueryBuilder()->delete(TagKind::class, 'k')->where('k.name LIKE :name')->setParameter('name', 'Test %')->getQuery()->execute();
        $this->service(TagCatalog::class)->reset();
        parent::tearDown();
    }

    public function testNestingKindsAndIssues(): void
    {
        $editor = $this->service(TagEditor::class);
        $catalog = $this->service(TagCatalog::class);
        $genre = $this->kind('Genre');

        // The parent is created with the kind, the sub-tag takes the kind of its parent
        $editor->assign('zz urban fantasy', null, 'Zz Fantasy');
        self::assertNull($catalog->kindOf('Zz Urban Fantasy'));
        $editor->assign('Zz Fantasy', $genre, null);
        self::assertSame($genre->getId(), $catalog->kindOf('ZZ URBAN FANTASY'), 'The kind goes down to the sub-tags');
        $editor->assign('Zz High Fantasy', null, 'zz fantasy');
        self::assertSame($genre->getId(), $catalog->kindOf('Zz High Fantasy'));

        self::assertSame(['Zz High Fantasy', 'Zz Urban Fantasy'], $catalog->children('Zz Fantasy'));
        self::assertSame(['Zz Fantasy'], $catalog->ancestors('Zz Urban Fantasy'));
        self::assertTrue($catalog->isParent('zz fantasy'));
        self::assertSame(['Zz Fantasy', 'Zz Urban Fantasy', 'Other'], $catalog->paths(['Zz Urban Fantasy', 'Other']));

        // A tag can't go under itself or its sub-tags
        try {
            $editor->assign('Zz Fantasy', $genre, 'Zz Urban Fantasy');
            self::fail('Cycles are refused');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $catalog->ancestors('Zz Fantasy'));
        }

        $audience = $this->kind('Audience');
        $editor->assign('Zz Adults', $audience, null);
        $editor->assign('Zz Young Adults', $audience, null);
        $issues = $catalog->issues(['Zz Fantasy', 'Zz Adults', 'Zz Young Adults', 'Whatever']);
        self::assertSame(['parent', 'several', 'unsorted'], array_column($issues, 'type'));
        self::assertSame(['missing'], array_column($catalog->issues(['Zz Adults']), 'type'), 'Genre is required');
        self::assertSame([], $catalog->issues(['Zz Urban Fantasy', 'Zz Adults']));
        self::assertSame(['parent', 'several', 'unsorted'], $catalog->marks(['Zz Fantasy', 'Zz Adults', 'Zz Young Adults', 'Whatever']));

        // Forgetting a parent moves its sub-tags up
        $editor->delete('Zz Fantasy');
        self::assertSame([], $catalog->ancestors('Zz Urban Fantasy'));
        self::assertSame($genre->getId(), $catalog->kindOf('Zz Urban Fantasy'));
    }

    public function testOnlyKindsOfSubTagsOnlyFlagParents(): void
    {
        $editor = $this->service(TagEditor::class);
        $catalog = $this->service(TagCatalog::class);
        $genre = $this->kind('Genre');
        $place = $this->kind('Place');
        self::assertTrue($genre->isLeafOnly());
        self::assertFalse($place->isLeafOnly());

        $editor->assign('Zz Fantasy', $genre, null);
        $editor->assign('Zz Urban Fantasy', null, 'Zz Fantasy');
        $editor->assign('Zz Europe', $place, null);
        $editor->assign('Zz Paris', null, 'Zz Europe');

        // "Europe" on a book is fine, "Fantasy" asks for a sub-genre
        self::assertTrue($catalog->isParent('Zz Europe'));
        self::assertFalse($catalog->mustUseSubtag('Zz Europe'));
        self::assertTrue($catalog->mustUseSubtag('Zz Fantasy'));
        self::assertSame(['parent'], array_column($catalog->issues(['Zz Fantasy', 'Zz Europe']), 'type'));
        self::assertSame([], $catalog->issues(['Zz Urban Fantasy', 'Zz Europe']));
    }

    public function testMergedTagsKeepTheirKindAndSubTags(): void
    {
        $editor = $this->service(TagEditor::class);
        $catalog = $this->service(TagCatalog::class);
        $editor->assign('Zz Sub', null, 'Zz Old Name');
        $editor->assign('Zz Old Name', $this->kind('Genre'), null);
        $book = $this->book('Dracula');
        $book->setTags(['Zz Old Name']);
        $this->service(EntityManagerInterface::class)->flush();

        $this->service(BookListMerger::class)->mergeTags(['Zz Old Name'], 'Zz New Name');
        self::assertNull($catalog->get('Zz Old Name'));
        self::assertSame(['Zz New Name'], $catalog->ancestors('Zz Sub'));
        self::assertSame($this->kind('Genre')->getId(), $catalog->kindOf('Zz New Name'));

        // Removing a tag from the books keeps what is known of it
        $this->service(BookListMerger::class)->mergeTags(['Zz New Name'], null);
        self::assertTrue($catalog->isParent('Zz New Name'));
    }

    public function testSearchFindsSubTagsAndFlagsParents(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $this->book('The Odyssey')->setTags(['Zz Urban Fantasy']);
        $this->book('Dracula')->setTags(['Zz Fantasy']);
        $em->flush();
        // Nesting re-indexes the books of both tags
        self::assertSame(2, $this->service(TagEditor::class)->reindex(['Zz Urban Fantasy', 'Zz Fantasy']));
        $this->service(TagEditor::class)->assign('Zz Urban Fantasy', $this->kind('Genre'), 'Zz Fantasy');

        $found = $this->search(new SearchCriteria('', ['tags' => ['Zz Fantasy']]));
        self::assertSame(['Dracula', 'The Odyssey'], $found);
        self::assertSame(['The Odyssey'], $this->search(new SearchCriteria('', ['tags' => ['Zz Urban Fantasy']])));
        // Dracula uses the parent itself
        self::assertSame(['Dracula'], $this->search(new SearchCriteria('', ['tags' => ['Zz Fantasy'], 'attention' => ['tags_parent']])));

        // Tags of different kinds are AND-ed, of the same kind OR-ed
        $catalog = $this->service(TagCatalog::class);
        self::assertSame(
            'tag_paths:=[`Zz Fantasy`,`Zz Urban Fantasy`] && tag_paths:=[`Zz Unknown`]',
            (new SearchCriteria('', ['tags' => ['Zz Fantasy', 'Zz Urban Fantasy', 'Zz Unknown']]))->toFilterBy(null, $catalog->filterGroup(...)),
        );
        self::assertSame(['tags' => ['Zz Fantasy', 'Zz Unknown']], SearchCriteria::filtersFromFilterQuery('tag_paths:=[`Zz Fantasy`] && tag_paths:=[`Zz Unknown`]'));

        // The facets: one group per kind, sub-tags under their parent
        $helper = $this->service(SearchHelper::class);
        $criteria = new SearchCriteria('', ['tags' => ['Zz Fantasy']]);
        $groups = $helper->prepareCriteria($criteria, 10)->execute()->getFacetGroups($criteria);
        $genre = array_values(array_filter($groups, static fn (array $group): bool => $group['label'] === 'Genre'))[0] ?? null;
        self::assertNotNull($genre);
        self::assertSame([['Zz Fantasy', 2, 0], ['Zz Urban Fantasy', 1, 1]], array_map(static fn (array $row): array => [$row['value'], $row['count'], $row['indent'] ?? 0], $genre['counts']));
    }

    /**
     * @return list<string> titles, sorted
     */
    private function search(SearchCriteria $criteria): array
    {
        $titles = array_map(static fn (Book $book): string => $book->getTitle(), $this->service(SearchHelper::class)->prepareCriteria($criteria, 50)->execute()->getBooks());
        sort($titles);

        return $titles;
    }

    private function kind(string $name): TagKind
    {
        $kind = $this->service(EntityManagerInterface::class)->getRepository(TagKind::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(TagKind::class, $kind);

        return $kind;
    }

    private function book(string $title): Book
    {
        $book = $this->service(BookRepository::class)->findOneBy(['title' => $title]);
        self::assertInstanceOf(Book::class, $book);

        return $book;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = static::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
