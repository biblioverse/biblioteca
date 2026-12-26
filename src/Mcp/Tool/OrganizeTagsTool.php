<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Entity\TagKind;
use App\Metadata\Tags\TagEditor;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\SecurityBundle\Security;

class OrganizeTagsTool
{
    use LibraryWideChange;

    public const int MAX_TAGS = 100;

    public function __construct(
        private readonly TagEditor $editor,
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
    ) {
    }

    /**
     * @param list<array{tag?: mixed, kind?: mixed, parent?: mixed}> $tags
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'organize_tags',
        description: 'Give tags a kind (one of list_tag_kinds) and/or nest them under a parent tag (created if needed; the tag takes the kind of its parent). Books keep their tags; searching a parent finds the books of its sub-tags, and in a kind of sub-tags only (see list_tag_kinds), books using a parent tag are flagged to get a sub-tag instead. Use parents for broad tags with several precise ones ("Fantasy" over "Urban Fantasy", "High Fantasy"). Up to 100 tags at once. Administrators only.',
    )]
    public function __invoke(
        #[Schema(
            items: ['type' => 'object', 'properties' => ['tag' => ['type' => 'string'], 'kind' => ['type' => 'string', 'description' => 'A kind of list_tag_kinds; empty to remove it'], 'parent' => ['type' => 'string', 'description' => 'The parent tag; empty for none']], 'required' => ['tag']],
            minItems: 1,
            maxItems: self::MAX_TAGS,
        )]
        array $tags,
    ): array {
        $this->requireAdmin($this->security);
        $kinds = [];
        foreach ($this->entityManager->getRepository(TagKind::class)->findAll() as $kind) {
            $kinds[mb_strtolower($kind->getName())] = $kind;
        }
        $done = [];
        $refused = [];
        // The affected books are re-indexed once, at the end
        $this->editor->deferred(function () use ($tags, $kinds, &$done, &$refused): void {
            foreach (array_slice($tags, 0, self::MAX_TAGS) as $item) {
                $name = is_string($item['tag'] ?? null) ? trim($item['tag']) : '';
                $kindName = is_string($item['kind'] ?? null) ? mb_strtolower(trim($item['kind'])) : '';
                $parent = is_string($item['parent'] ?? null) ? trim($item['parent']) : '';
                if ($name === '') {
                    continue;
                }
                if ($kindName !== '' && !isset($kinds[$kindName])) {
                    $refused[] = ['tag' => $name, 'reason' => sprintf('unknown kind "%s"', $kindName)];
                    continue;
                }
                try {
                    $tag = $this->editor->assign($name, $kinds[$kindName] ?? null, $parent === '' ? null : $parent);
                    $done[] = ['tag' => $tag->getName(), 'kind' => $tag->getKind()?->getName(), 'parent' => $tag->getParent()?->getName()];
                } catch (\InvalidArgumentException $e) {
                    $refused[] = ['tag' => $name, 'reason' => $e->getMessage()];
                }
            }
        });
        if ($done === [] && $refused !== []) {
            throw new ToolCallException('No tag changed: '.implode('; ', array_map(static fn (array $r): string => $r['tag'].': '.$r['reason'], $refused)));
        }

        return ['organized' => $done, 'refused' => $refused];
    }
}
