<?php

declare(strict_types=1);

namespace App\Service\Search\Group;

class SerieCollection extends AbstractGroupCollection
{
    #[\Override]
    protected static function getType(): GroupType
    {
        return GroupType::Series;
    }
}
