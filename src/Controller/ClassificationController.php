<?php

declare(strict_types=1);

namespace App\Controller;

use App\Metadata\Thema\ThemaScheme;
use App\Repository\BookRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Browse the library by its Thema classification: the tree of subjects and qualifiers, with the number of books under each code.
 *
 * @phpstan-type Node array{code: string, label: string, count: int, children: list<array<string, mixed>>}
 */
class ClassificationController extends AbstractController
{
    public function __construct(
        private readonly ThemaScheme $scheme,
        private readonly BookRepository $bookRepository,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/classification', name: 'app_classification', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $all = $request->query->getBoolean('all');
        $counts = $this->bookRepository->getThemaCounts();
        $locale = $this->translator->getLocale();

        $subjects = [];
        $qualifiers = [];
        foreach ($this->scheme->children(null) as $code) {
            $node = $this->node($code, $counts, $locale, $all);
            if ($node !== null) {
                if (ctype_digit($code[0])) {
                    $qualifiers[] = $node;
                } else {
                    $subjects[] = $node;
                }
            }
        }

        return $this->render('classification/index.html.twig', [
            'imported' => $this->scheme->isImported(),
            'all' => $all,
            'subjects' => $subjects,
            'qualifiers' => $qualifiers,
            'unclassified' => $this->bookRepository->count(['thema' => null]),
            'books' => $this->bookRepository->count(),
        ]);
    }

    /**
     * @param array<string, int> $counts
     *
     * @return Node|null null when no book is under the code (and empty codes are hidden)
     */
    private function node(string $code, array $counts, string $locale, bool $all): ?array
    {
        $count = $counts[$code] ?? 0;
        if (!$all && $count === 0) {
            return null;
        }
        $children = [];
        foreach ($this->scheme->children($code) as $child) {
            $node = $this->node($child, $counts, $locale, $all);
            if ($node !== null) {
                $children[] = $node;
            }
        }

        return ['code' => $code, 'label' => $this->scheme->label($code, $locale), 'count' => $count, 'children' => $children];
    }
}
