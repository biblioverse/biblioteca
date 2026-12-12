<?php

declare(strict_types=1);

// src/Twig/AppExtension.php

namespace App\Twig;

use App\Service\FilteredBookUrlGenerator;
use Symfony\Component\Routing\RouterInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class FilteredBookUrl extends AbstractExtension
{
    public function __construct(private readonly FilteredBookUrlGenerator $filteredBookUrlGenerator, private readonly RouterInterface $router)
    {
    }

    /**
     * @codeCoverageIgnore
     */
    #[\Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction('filter_book_url', $this->filteredBookUrl(...)),
        ];
    }

    public function filteredBookUrl(array $params): string
    {
        // A single author or serie has its own page
        if (count($params) === 1) {
            $key = array_key_first($params);
            $value = $params[$key];
            if (is_array($value) && count($value) === 1) {
                $value = reset($value);
            }
            if (in_array($key, ['authors', 'serie'], true) && is_scalar($value)) {
                return $this->router->generate($key === 'authors' ? 'app_author_detail' : 'app_serie_detail', ['name' => (string) $value]);
            }
        }

        return $this->router->generate('app_allbooks', $this->filteredBookUrlGenerator->getParametersArray($params));
    }
}
