<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\McpToken;
use App\Repository\McpTokenRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * Authenticates MCP clients by their "Authorization: Bearer <token>" header.
 */
final readonly class McpTokenHandler implements AccessTokenHandlerInterface
{
    public function __construct(
        private McpTokenRepository $repository,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    #[\Override]
    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        $now = $this->clock->now();
        $token = $accessToken === '' ? null : $this->repository->findOneByToken($accessToken);
        if (!$token instanceof McpToken || $token->isExpired($now)) {
            throw new BadCredentialsException('Invalid credentials.');
        }

        // Clients call many tools in a row: the last use only needs to be roughly right, no need to write it every time
        $lastUsed = $token->getLastUsedAt();
        if (!$lastUsed instanceof \DateTimeImmutable || $lastUsed < $now->modify('-1 minute')) {
            $token->touch($now);
            $this->entityManager->flush();
        }

        return new UserBadge($token->getUser()->getUserIdentifier());
    }
}
