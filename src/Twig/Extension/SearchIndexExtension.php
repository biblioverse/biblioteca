<?php

declare(strict_types=1);

namespace App\Twig\Extension;

use App\Service\Search\EmbeddingPause;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class SearchIndexExtension extends AbstractExtension
{
    public function __construct(private readonly EmbeddingPause $pause)
    {
    }

    #[\Override]
    public function getFunctions(): array
    {
        return [new TwigFunction('search_index_state', $this->state(...))];
    }

    /**
     * @return 'paused'|'outdated'|'stale'|null paused by an admin (but not working: the index predates the embedding
     *                                          source), or resumed but not populated since
     */
    public function state(): ?string
    {
        return match (true) {
            $this->pause->isPaused() => $this->pause->indexKeepsEmbeddings() ? 'paused' : 'outdated',
            $this->pause->isStale() => 'stale',
            default => null,
        };
    }
}
