<?php

namespace App\Repository;

use App\Entity\AuthorAlias;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AuthorAlias>
 */
class AuthorAliasRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AuthorAlias::class);
    }

    /**
     * @return array<string, string> alias key => canonical name
     */
    public function map(): array
    {
        /** @var list<array{aliasKey: string, canonical: string}> $rows */
        $rows = $this->createQueryBuilder('a')->select('a.aliasKey', 'a.canonical')->getQuery()->getArrayResult();

        return array_column($rows, 'canonical', 'aliasKey');
    }
}
