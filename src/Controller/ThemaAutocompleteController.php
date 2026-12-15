<?php

declare(strict_types=1);

namespace App\Controller;

use App\Metadata\Thema\ThemaScheme;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Thema codes for the book form: searched by label (in both languages) or by code.
 */
#[IsGranted('ROLE_ADMIN')]
class ThemaAutocompleteController extends AbstractController
{
    public function __construct(private readonly ThemaScheme $scheme, private readonly TranslatorInterface $translator)
    {
    }

    // Not under /autocomplete/{alias}: that route belongs to UX Autocomplete
    #[Route('/thema/autocomplete', name: 'app_autocomplete_thema')]
    public function __invoke(Request $request): JsonResponse
    {
        $locale = $this->translator->getLocale();
        $scheme = $this->scheme;
        $results = array_map(static fn (string $code): array => ['value' => $code, 'text' => self::text($scheme, $code, $locale)], $scheme->search($request->query->getString('query'), $locale));

        return new JsonResponse(['results' => $results]);
    }

    /**
     * "Fiction › Crime › Police procedural (FFP)": the path says where the code is in the tree.
     */
    public static function text(ThemaScheme $scheme, string $code, string $locale): string
    {
        $labels = array_map(static fn (string $c): string => $scheme->label($c, $locale), $scheme->path($code));

        return ($labels === [] ? $code : implode(' › ', $labels)).' ('.$code.')';
    }
}
