<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Mcp\MissingBookView;
use App\Repository\MissingBookRepository;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Symfony\Bundle\SecurityBundle\Security;

class RemoveMissingBooksTool
{
    use LibraryWideChange;

    public function __construct(
        private readonly MissingBookRepository $missingBooks,
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
    ) {
    }

    /**
     * @param list<int> $ids
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'remove_missing_books',
        description: 'Remove volumes recorded with add_missing_books by mistake: they do not exist, or the user does not want them. No need to remove those added to the library since, they are no longer listed. Books of the library are never touched. Administrators only.',
    )]
    public function __invoke(
        #[Schema(description: 'Ids given by list_missing_books (not book ids)', items: ['type' => 'integer'], minItems: 1, maxItems: 100)]
        array $ids,
    ): array {
        $this->requireAdmin($this->security, 'Only an administrator can remove missing books.');
        $ids = array_values(array_unique(array_map(intval(...), array_filter($ids, is_numeric(...)))));
        $removed = [];
        foreach ($this->missingBooks->findBy(['id' => $ids]) as $missing) {
            $removed[] = MissingBookView::of($missing);
            $this->entityManager->remove($missing);
        }
        $this->entityManager->flush();

        return ['removed' => $removed, 'not_found' => array_values(array_diff($ids, array_column($removed, 'id')))];
    }
}
