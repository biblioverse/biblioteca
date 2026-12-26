<?php

declare(strict_types=1);

namespace App\Twig\Extension;

use App\ErrorHandling\ErrorReference;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class ErrorExtension extends AbstractExtension
{
    public function __construct(private readonly ErrorReference $reference)
    {
    }

    #[\Override]
    public function getFunctions(): array
    {
        return [new TwigFunction('error_reference', $this->reference->get(...))];
    }
}
