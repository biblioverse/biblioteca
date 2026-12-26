<?php

declare(strict_types=1);

namespace App\Service\Search\Group;

/**
 * Book groups indexed in their own Typesense collection, so the search can return them directly.
 */
enum GroupType: string
{
    case Authors = 'authors';
    case Series = 'series';

    /**
     * Typesense collection (alias). The test env uses its own, so running the tests never replaces the dev index.
     */
    public function collectionName(): string
    {
        $env = $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? 'dev';

        return $env === 'test' ? $this->value.'_test' : $this->value;
    }

    /**
     * Book field holding the group name, used to filter the books of a group.
     */
    public function bookField(): string
    {
        return match ($this) {
            self::Authors => 'authors',
            self::Series => 'serie',
        };
    }

    /**
     * Document id for a group name: Typesense ids can't hold every character a name can.
     */
    public function documentId(string $name): string
    {
        return md5($name);
    }
}
