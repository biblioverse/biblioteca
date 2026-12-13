<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\McpToken;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<McpToken>
 */
class McpTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, McpToken::class);
    }

    public function findOneByToken(string $token): ?McpToken
    {
        return $this->findOneBy(['tokenHash' => self::hashToken($token)]);
    }

    /**
     * @return list<McpToken>
     */
    public function findByUser(User $user): array
    {
        return array_values($this->findBy(['user' => $user], ['createdAt' => 'DESC']));
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
