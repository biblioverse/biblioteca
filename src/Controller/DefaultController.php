<?php

namespace App\Controller;

use App\Entity\BookInteraction;
use App\Entity\User;
use App\Enum\ReadStatus;
use App\Repository\BookInteractionRepository;
use App\Repository\BookRepository;
use App\Service\BookFileSystemManagerInterface;
use App\Service\Home\HomeFeed;
use App\Service\Home\LibraryHealth;
use App\Service\ReadingStatsService;
use App\Service\ReadingTimeline;
use App\Service\Search\SearchHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class DefaultController extends AbstractController
{
    public function __construct(private readonly BookRepository $bookRepository, private readonly BookInteractionRepository $bookInteractionRepository, private readonly SearchHelper $helper, private readonly BookFileSystemManagerInterface $bookFileSystemManager, private readonly EntityManagerInterface $entityManager, private readonly ReadingStatsService $readingStatsService, private readonly ReadingTimeline $readingTimeline, private readonly HomeFeed $feed, private readonly LibraryHealth $health)
    {
    }

    #[Route('/', name: 'app_dashboard')]
    public function index(): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $reading = $this->feed->continueReading($user);
        $shown = array_map(static fn (BookInteraction $interaction): int => (int) $interaction->getBook()->getId(), $reading);
        $upNext = $this->feed->upNext($user, $shown);
        $shown = [...$shown, ...array_map(static fn (array $entry): int => (int) $entry['book']->getId(), $upNext)];
        $because = $this->feed->becauseYouRead($user, $shown);
        // Without books to compare (no embedding model, nothing finished yet): books of two of the library's tags
        $inspiration = [];
        if ($because === null) {
            $tags = $this->bookRepository->getAllTags();
            $keys = $tags === [] ? [] : array_rand($tags, min(count($tags), 2));
            foreach (is_array($keys) ? $keys : [] as $key) {
                $inspiration[] = [...$tags[$key], 'books' => $this->helper->prepareQuery('', 'tags:=`'.$key.'`', perPage: 3)->execute()->getBooks()];
            }
        }

        return $this->render('default/dashboard.html.twig', [
            'current' => $reading[0] ?? null,
            'currentDays' => isset($reading[0]) ? $this->feed->daysSince($reading[0]) : null,
            'reading' => array_slice($reading, 1),
            'upNext' => $upNext,
            'because' => $because,
            'inspiration' => $inspiration,
            'health' => $this->isGranted('ROLE_ADMIN') ? $this->health->summary() : null,
            'stats' => $this->readingStatsService->getStats($user),
        ]);
    }

    #[Route('/reading-list', name: 'app_readinglist')]
    public function readingList(): Response
    {
        $readList = $this->bookInteractionRepository->getFavourite(hideFinished: false);
        $statuses = [
            'unread' => [],
            'finished' => [],
        ];
        foreach ($readList as $bookInteraction) {
            if ($bookInteraction->getReadStatus() === ReadStatus::Finished) {
                $statuses['finished'][] = $bookInteraction->getBook();
            } else {
                $statuses['unread'][] = $bookInteraction->getBook();
            }
        }

        return $this->render('default/readingList.html.twig', [
            'readlist' => $statuses,
        ]);
    }

    #[Route('/all', name: 'app_allbooks')]
    public function allbooks(): Response
    {
        return $this->render('default/index.html.twig');
    }

    #[Route('/timeline', name: 'app_timeline')]
    public function timeline(Request $request): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $types = $this->bookRepository->getReadTypes();
        $type = $request->query->getString('type', 'all');
        if ($type !== 'all' && !in_array($type, $types, true)) {
            $type = 'all';
        }
        $countPerYear = $this->readingTimeline->countPerYear($user, $type);
        $year = $request->query->getString('year');
        $offset = $request->query->has('offset')
            ? $request->query->getInt('offset')
            : ($year !== '' ? $this->readingTimeline->offsetOfYear($countPerYear, $year === 'none' ? '' : $year) : 0);

        $chunk = $this->readingTimeline->chunk($user, $type, $offset);
        $nextUrl = $chunk['nextOffset'] === null ? null : $this->generateUrl('app_timeline', ['type' => $type, 'offset' => $chunk['nextOffset'], 'partial' => 1]);

        if ($request->query->getBoolean('partial')) {
            $response = $this->render('default/_timeline_groups.html.twig', [
                'groups' => $chunk['groups'],
                'countPerYear' => $countPerYear,
            ]);
            $response->headers->set('X-Timeline-Next', $nextUrl ?? '');

            return $response;
        }

        return $this->render('default/timeline.html.twig', [
            'groups' => $chunk['groups'],
            'countPerYear' => $countPerYear,
            'nextUrl' => $nextUrl,
            // Without JavaScript, the next chunk opens as a page
            'moreUrl' => $chunk['nextOffset'] === null ? null : $this->generateUrl('app_timeline', ['type' => $type, 'offset' => $chunk['nextOffset']]),
            'offset' => $offset,
            'type' => $type,
            'types' => $types,
        ]);
    }

    /**
     * Former URLs of the timeline (one page per year).
     */
    #[Route('/timeline/{type}/{year?}', name: 'app_timeline_legacy')]
    public function timelineLegacy(string $type, ?string $year): Response
    {
        return $this->redirectToRoute('app_timeline', array_filter([
            'type' => $type === 'all' ? null : $type,
            'year' => $year === 'null' ? 'none' : $year,
        ], static fn (?string $value): bool => $value !== null), Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/not-verified', name: 'app_notverified')]
    #[IsGranted('ROLE_ADMIN')]
    public function notverified(Request $request): Response
    {
        // Check if sort parameters are provided in the request
        $sortBy = $request->query->getString('sort', $request->cookies->getString('notverified_sort', 'path'));
        $sortOrder = $request->query->getString('order', $request->cookies->getString('notverified_order', 'asc'));

        // Validate sort order
        if (!in_array($sortOrder, ['asc', 'desc'], true)) {
            $sortOrder = 'asc';
        }

        // Validate sort by
        if (!in_array($sortBy, ['title', 'serie', 'path'], true)) {
            $sortBy = 'path';
        }
        $orderBy = match ($sortBy) {
            'title' => ['title' => $sortOrder],
            'serie' => ['serie' => $sortOrder, 'serieIndex' => $sortOrder],
            default => ['bookPath' => $sortOrder, 'bookFilename' => $sortOrder],
        };

        $books = $this->bookRepository->findBy(['verified' => false], $orderBy, 100);

        $action = $request->isMethod('POST') ? $request->request->getString('action') : '';
        if ($action !== '') {
            if (!$this->isCsrfTokenValid('notverified_action', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token');
            }
            switch ($action) {
                case 'relocate':
                    if ($this->isGranted('RELOCATE')) {
                        $success = true;
                        foreach ($books as $book) {
                            if (!$this->bookFileSystemManager->needsRelocation($book)) {
                                continue;
                            }
                            try {
                                $book = $this->bookFileSystemManager->renameFiles($book);
                                $this->entityManager->persist($book);
                            } catch (\Exception $e) {
                                $success = false;
                                $this->addFlash('danger', 'Error while relocating files: '.$e->getMessage());
                            }
                        }
                        $this->entityManager->flush();
                        if ($success) {
                            $this->addFlash('success', 'Files relocated');
                        }
                    } else {
                        $this->addFlash('danger', 'You do not have the permission to relocate files');
                    }

                    return $this->redirectToRoute('app_notverified');
                case 'extract':
                    $success = true;

                    foreach ($books as $book) {
                        try {
                            $book = $this->bookFileSystemManager->extractCover($book);
                            $this->entityManager->persist($book);
                        } catch (\Exception $e) {
                            $success = false;
                            $this->addFlash('danger', $e->getMessage());
                        }
                    }
                    $this->entityManager->flush();
                    if ($success) {
                        $this->addFlash('success', 'Covers extracted');
                    }

                    return $this->redirectToRoute('app_notverified');
                case 'validate':
                    try {
                        foreach ($books as $book) {
                            $book->setVerified(true);
                            $this->entityManager->persist($book);
                        }
                        $this->entityManager->flush();
                        $this->addFlash('success', 'Books validated');
                    } catch (\Exception $e) {
                        $this->addFlash('error', $e->getMessage());
                    }

                    return $this->redirectToRoute('app_notverified');
                default:
                    throw new \Exception('Invalid action');
            }
        }

        $response = $this->render('default/notverified.html.twig', [
            'books' => $books,
            'currentSort' => $sortBy,
            'currentOrder' => $sortOrder,
        ]);

        // Set cookies if sort parameters were provided in the request
        if ($request->query->getString('sort') !== '' || $request->query->getString('order') !== '') {
            $farAway = strtotime('+1 year');

            $farAway = (string) $farAway;
            $response->headers->setCookie(
                new Cookie('notverified_sort', $sortBy, $farAway, '/', null, false, false)
            );
            $response->headers->setCookie(
                new Cookie('notverified_order', $sortOrder, $farAway, '/', null, false, false)
            );
        }

        return $response;
    }
}
