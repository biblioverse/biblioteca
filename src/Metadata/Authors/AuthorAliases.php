<?php

namespace App\Metadata\Authors;

use App\Entity\AuthorAlias;
use App\Repository\AuthorAliasRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The author spellings the library replaces: recorded when authors are merged or renamed, applied to every book saved.
 */
final class AuthorAliases implements ResetInterface
{
    /** @var array<string, string>|null alias key => canonical name */
    private ?array $map = null;

    public function __construct(private readonly AuthorAliasRepository $repository, private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * The names with the remembered spellings replaced.
     *
     * @param array<string> $names
     *
     * @return list<string>
     */
    public function canonicalize(array $names): array
    {
        $this->map ??= $this->repository->map();

        return array_values(array_map(fn (string $name): string => $this->map[AuthorAlias::key($name)] ?? $name, $names));
    }

    /**
     * Remembers that these spellings are $canonical (to flush by the caller).
     *
     * @param array<string> $variants
     */
    public function remember(array $variants, string $canonical): void
    {
        $canonicalKey = AuthorAlias::key($canonical);
        if ($canonicalKey === '') {
            return;
        }
        $variantKeys = [];
        foreach ($variants as $variant) {
            $key = AuthorAlias::key($variant);
            if ($key !== '' && $key !== $canonicalKey) {
                $variantKeys[$key] = trim($variant);
            }
        }

        foreach ($this->repository->findAll() as $alias) {
            if ($alias->getAliasKey() === $canonicalKey) {
                // The kept spelling is no longer replaced
                $this->entityManager->remove($alias);
            } elseif (isset($variantKeys[AuthorAlias::key($alias->getCanonical())])) {
                // Spellings that led to a merged name now lead to the kept one
                $alias->setCanonical($canonical);
            }
            if (isset($variantKeys[$alias->getAliasKey()])) {
                $alias->setCanonical($canonical);
                unset($variantKeys[$alias->getAliasKey()]);
            }
        }
        foreach ($variantKeys as $variant) {
            $this->entityManager->persist(new AuthorAlias($variant, $canonical));
        }
        $this->map = null;
    }

    public function forget(AuthorAlias $alias): void
    {
        $this->entityManager->remove($alias);
        $this->map = null;
    }

    #[\Override]
    public function reset(): void
    {
        $this->map = null;
    }
}
