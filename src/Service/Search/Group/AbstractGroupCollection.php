<?php

declare(strict_types=1);

namespace App\Service\Search\Group;

use Biblioverse\TypesenseBundle\Mapper\Fields\FieldMapping;
use Biblioverse\TypesenseBundle\Mapper\Mapping\Mapping;
use Biblioverse\TypesenseBundle\Mapper\Options\CollectionOptions;
use Biblioverse\TypesenseBundle\Mapper\StandaloneCollectionManagerInterface;
use Biblioverse\TypesenseBundle\Type\DataTypeEnum;

/**
 * Collection of book groups (authors, series), filled by "biblioverse:typesense:populate".
 */
abstract class AbstractGroupCollection implements StandaloneCollectionManagerInterface
{
    public function __construct(private readonly GroupAggregator $aggregator)
    {
    }

    abstract protected static function getType(): GroupType;

    #[\Override]
    public static function getName(): string
    {
        return static::getType()->collectionName();
    }

    #[\Override]
    public function getMapping(): Mapping
    {
        $mapping = new Mapping(collectionOptions: new CollectionOptions(
            tokenSeparators: [' ', '-', "'", '.'],
            defaultSortingField: 'book_count',
        ));
        $mapping
            ->addField(new FieldMapping(name: 'id', type: DataTypeEnum::STRING))
            ->addField(new FieldMapping(name: 'name', type: DataTypeEnum::STRING, infix: true))
            ->addField(new FieldMapping(name: 'book_count', type: DataTypeEnum::INT32))
            // Series of an author, authors of a series: searched with a low weight
            ->addField(new FieldMapping(name: 'related', type: DataTypeEnum::STRING_ARRAY, optional: true))
            // Display only
            ->addField(new FieldMapping(name: 'cover', type: DataTypeEnum::STRING, optional: true, index: false))
            ->addField(new FieldMapping(name: 'last_index', type: DataTypeEnum::FLOAT, optional: true, index: false));

        return $mapping;
    }

    #[\Override]
    public function getData(): \Generator
    {
        yield from array_values($this->aggregator->aggregate(static::getType()));
    }

    #[\Override]
    public function getDataCount(): ?int
    {
        return null;
    }
}
