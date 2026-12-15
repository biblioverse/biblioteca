<?php

declare(strict_types=1);

namespace App\Twig\Extension;

use App\Metadata\Thema\ThemaScheme;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Attribute\AsTwigFunction;

/**
 * thema_label(code), thema_path(code): Thema codes for display, in the reader's language.
 */
final readonly class ThemaExtension
{
    public function __construct(private ThemaScheme $scheme, private TranslatorInterface $translator)
    {
    }

    #[AsTwigFunction('thema_label')]
    public function label(string $code): string
    {
        return $this->scheme->label($code, $this->translator->getLocale());
    }

    /**
     * @return list<array{code: string, label: string}> from the top-level code to this one
     */
    #[AsTwigFunction('thema_path')]
    public function path(string $code): array
    {
        $path = $this->scheme->path($code);

        return array_map(fn (string $c): array => ['code' => $c, 'label' => $this->label($c)], $path === [] ? [$code] : $path);
    }
}
