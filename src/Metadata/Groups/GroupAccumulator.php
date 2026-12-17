<?php

declare(strict_types=1);

namespace App\Metadata\Groups;

/**
 * A series or an author being gathered by BookGroups, one book at a time.
 *
 * @internal
 */
final class GroupAccumulator
{
    /** @var list<array{id: int, title: string, index: ?float, created: int, cover: ?string, done: bool}> */
    public array $books = [];

    /** @var array<int|string, int> other authors (of a series) or series (of an author), with their number of books */
    public array $related = [];

    /** @var array<int|string, int> tags and their parents, with their number of books (numeric tags become int keys) */
    public array $tags = [];

    public int $finished = 0;

    public bool $started = false;

    public int $added = 0;

    public int $activity = 0;

    public function __construct(public readonly string $name)
    {
    }
}
