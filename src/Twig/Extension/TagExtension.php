<?php

declare(strict_types=1);

namespace App\Twig\Extension;

use App\Metadata\Tags\TagCatalog;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Tags as the library knows them: grouped by kind, with what is wrong with them.
 *
 * @phpstan-import-type Issue from TagCatalog
 */
class TagExtension extends AbstractExtension
{
    public function __construct(private readonly TagCatalog $catalog)
    {
    }

    #[\Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction('tag_groups', $this->groups(...)),
            new TwigFunction('tag_issues', $this->issues(...)),
            new TwigFunction('tag_path', $this->path(...)),
        ];
    }

    /**
     * @param array<string>|null $tags
     *
     * @return list<array{kind: ?string, tags: list<string>}> by kind, in the kinds order, the tags without kind last
     */
    public function groups(?array $tags): array
    {
        $byKind = [];
        foreach ($tags ?? [] as $tag) {
            $kind = $this->catalog->kindOf($tag);
            $byKind[$kind !== null && $this->catalog->kind($kind) !== null ? $kind : 0][] = $tag;
        }
        $groups = [];
        foreach ($this->catalog->kinds() as $id => $kind) {
            if (isset($byKind[$id])) {
                $groups[] = ['kind' => $kind['name'], 'tags' => $byKind[$id]];
            }
        }
        if (isset($byKind[0])) {
            $groups[] = ['kind' => null, 'tags' => $byKind[0]];
        }

        return $groups;
    }

    /**
     * @param array<string>|null $tags
     *
     * @return list<Issue>
     */
    public function issues(?array $tags): array
    {
        return $this->catalog->issues($tags ?? []);
    }

    /**
     * "Fantasy › Urban Fantasy".
     */
    public function path(string $tag): string
    {
        return implode(' › ', [...$this->catalog->ancestors($tag), $tag]);
    }
}
