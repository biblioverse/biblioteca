<?php

declare(strict_types=1);

namespace App\Service\Search\Group;

class AuthorCollection extends AbstractGroupCollection
{
    #[\Override]
    protected static function getType(): GroupType
    {
        return GroupType::Authors;
    }
}
