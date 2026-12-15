<?php

declare(strict_types=1);

namespace App\Tests\Metadata\Thema;

use App\Entity\Book;
use App\Entity\ThemaCode;
use App\Metadata\Thema\ThemaImporter;
use App\Metadata\Thema\ThemaScheme;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Importing a Thema code list and reading it. The test data imitates the format of EDItEUR's files with made-up
 * headings (the real list is downloaded by each instance, it is not part of the code).
 */
class ThemaTest extends KernelTestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->dir = sys_get_temp_dir().'/biblioteca-thema-'.uniqid();
        mkdir($this->dir);
        $this->clear();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->clear();
        $files = glob($this->dir.'/*');
        array_map(unlink(...), $files === false ? [] : $files);
        rmdir($this->dir);
        parent::tearDown();
    }

    public function testImportAndRead(): void
    {
        $result = $this->import([
            ['Z', '', 'Test fiction', 'Fiction de test'],
            ['ZF', 'Z', 'Test crime stories', 'Histoires criminelles de test', 'Use for detectives'],
            ['ZFP', 'ZF', 'Test crime: police', 'Crime de test : police'],
            ['ZL', 'Z', 'Test space stories', 'Histoires spatiales de test'],
            ['9D', '', 'Test places: Europe', 'Lieux de test : Europe'],
        ]);
        self::assertSame(['created' => 5, 'updated' => 0, 'total' => 5], $result);

        $scheme = $this->scheme();
        self::assertSame(['Z', 'ZF', 'ZFP'], $scheme->path('ZFP'));
        self::assertSame(['ZF', 'ZL'], $scheme->children('Z'));
        self::assertSame('Crime de test : police', $scheme->label('ZFP', 'fr'));
        self::assertSame('Test crime: police', $scheme->label('ZFP', 'en'));
        self::assertSame('ZZZ', $scheme->label('ZZZ'));
        self::assertSame(['ZF', 'ZFP'], $this->testCodes($scheme->search('crime', 'en')));
        self::assertSame(['ZFP'], $this->testCodes($scheme->search('crime police', 'fr')));
        self::assertSame(['ZL'], $this->testCodes($scheme->search('spatiales', 'en')), 'The other language is searched too');
        self::assertSame([], $this->testCodes($scheme->search('europe', 'en', qualifiers: false)));
        self::assertSame('Use for detectives', $scheme->get('ZF')['notes'] ?? null);

        // Importing again updates
        $result = $this->import([['Z', '', 'Test fiction, renamed', 'Fiction de test']]);
        self::assertSame(['created' => 0, 'updated' => 1, 'total' => 1], $result);
        self::assertSame('Test fiction, renamed', $this->scheme()->label('Z'));
    }

    public function testBookCodes(): void
    {
        $book = (new Book())->setThema(['zfp', ' 9D ', 'ZFP', 'not a code!', 'ZL']);

        self::assertSame(['ZFP', '9D', 'ZL'], $book->getThema());
        self::assertSame(['ZFP', 'ZL'], $book->getThemaSubjects());
        self::assertSame(['9D'], $book->getThemaQualifiers());
        self::assertSame(['Z', 'ZF', 'ZFP', '9', '9D', 'ZL'], $book->getThemaIndex());
        self::assertSame([], (new Book())->getThema());
    }

    /**
     * @param list<array{0: string, 1: string, 2: string, 3: string, 4?: string}> $codes code, parent, English, French, notes
     *
     * @return array{created: int, updated: int, total: int}
     */
    private function import(array $codes): array
    {
        foreach (['en' => 2, 'fr' => 3] as $language => $column) {
            $entries = array_map(static fn (array $code): array => ['CodeValue' => $code[0], 'CodeDescription' => $code[$column], 'CodeNotes' => $code[4] ?? '', 'CodeParent' => $code[1], 'IssueNumber' => 1, 'Modified' => ''], $codes);
            file_put_contents($this->dir.'/'.$language.'.json', json_encode(['CodeList' => ['CodeListNumber' => 214, 'ThemaCodes' => ['Code' => $entries]]], JSON_THROW_ON_ERROR));
        }
        $importer = static::getContainer()->get(ThemaImporter::class);
        self::assertInstanceOf(ThemaImporter::class, $importer);

        return $importer->import($this->dir.'/en.json', $this->dir.'/fr.json');
    }

    /**
     * @param list<string> $codes
     *
     * @return list<string>
     */
    private function testCodes(array $codes): array
    {
        return array_values(array_filter($codes, static fn (string $code): bool => $code[0] === 'Z' || $code[0] === '9'));
    }

    private function scheme(): ThemaScheme
    {
        $scheme = static::getContainer()->get(ThemaScheme::class);
        self::assertInstanceOf(ThemaScheme::class, $scheme);

        return $scheme;
    }

    /**
     * The test codes only (Z and 9 are not used by Thema): the real list may be imported.
     */
    private function clear(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->createQueryBuilder()->delete(ThemaCode::class, 't')->where('t.code IN (:codes)')->setParameter('codes', ['Z', 'ZF', 'ZFP', 'ZL', '9D'])->getQuery()->execute();
        $em->clear();
        $this->scheme()->reset();
    }
}
