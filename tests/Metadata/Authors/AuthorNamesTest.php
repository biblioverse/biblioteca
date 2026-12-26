<?php

declare(strict_types=1);

namespace App\Tests\Metadata\Authors;

use App\Metadata\Authors\AuthorNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AuthorNamesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sameNames(): iterable
    {
        yield 'initials with spaces' => ['J. R. R. Tolkien', 'J.R.R. Tolkien'];
        yield 'last name first' => ['Tolkien, J.R.R.', 'J.R.R. Tolkien'];
        yield 'case' => ['VICTOR HUGO', 'Victor Hugo'];
        yield 'accents' => ['Hergé', 'Herge'];
        yield 'order' => ['Hugo Victor', 'Victor Hugo'];
        yield 'hyphen' => ['Jean-Paul Sartre', 'Jean Paul Sartre'];
    }

    #[DataProvider('sameNames')]
    public function testSameKey(string $a, string $b): void
    {
        self::assertSame(AuthorNames::key($a), AuthorNames::key($b));
    }

    public function testDifferentPeopleKeepDifferentKeys(): void
    {
        self::assertNotSame(AuthorNames::key('Alexandre Dumas'), AuthorNames::key('Alexandre Dumas Fils'));
        self::assertNotSame(AuthorNames::key('Anne Brontë'), AuthorNames::key('Emily Brontë'));
    }

    public function testSimilarity(): void
    {
        self::assertGreaterThanOrEqual(0.85, AuthorNames::similarity(AuthorNames::key('Fyodor Dostoevsky'), AuthorNames::key('Fyodor Dostoyevsky')));
        self::assertLessThan(0.85, AuthorNames::similarity(AuthorNames::key('Anne Brontë'), AuthorNames::key('Emily Brontë')));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function problems(): iterable
    {
        yield 'unknown' => ['Unknown', 'placeholder'];
        yield 'collectif' => ['Collectif', 'placeholder'];
        yield 'file name' => ['Melville - Moby Dick - 01', 'filename'];
        yield 'volume number' => ['Goscinny 05', 'filename'];
        yield 'two people' => ['Goscinny & Uderzo', 'several'];
        yield 'two people in French' => ['Goscinny et Uderzo', 'several'];
        yield 'translator' => ['Jean Dupont (Traduction)', 'role'];
        yield 'fine' => ['René Goscinny', null];
        yield 'last name first is fine' => ['Tolkien, J.R.R.', null];
        yield 'single name is fine' => ['Homer', null];
    }

    #[DataProvider('problems')]
    public function testProblem(string $name, ?string $expected): void
    {
        self::assertSame($expected, AuthorNames::problem($name));
    }
}
