<?php

namespace App\Controller;

use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\EreaderEmail;
use App\Entity\Library;
use App\Entity\User;
use App\Enum\ReadStatus;
use App\Exception\BookAlreadyAdded;
use App\Exception\BookFileNotFound;
use App\Library\Libraries;
use App\Library\LibraryMover;
use App\Library\Storage\StorageException;
use App\Repository\BookRepository;
use App\Repository\EreaderEmailRepository;
use App\Repository\ShelfRepository;
use App\Security\Voter\BookVoter;
use App\Security\Voter\RelocationVoter;
use App\Service\BookFiles\BookFileResponse;
use App\Service\BookFiles\ReaderPages;
use App\Service\BookFiles\UploadLimits;
use App\Service\BookFileSystemManagerInterface;
use App\Service\BookManager;
use App\Service\BookProgressionService;
use App\Service\EpubMetadataService;
use App\Service\EreaderEmailService;
use App\Service\Search\SimilarBooks;
use App\Service\SeriesReadingListService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/books')]
class BookController extends AbstractController
{
    public function __construct(
        private readonly BookProgressionService $bookProgressionService,
        private readonly SeriesReadingListService $seriesReadingListService,
        private readonly BookManager $bookManager,
        private readonly EpubMetadataService $epubMetadataService,
        private readonly EreaderEmailService $ereaderEmailService,
        private readonly BookRepository $bookRepository,
        private readonly SimilarBooks $similarBooks,
        private readonly BookFileSystemManagerInterface $fileSystemManager,
        private readonly ReaderPages $readerPages,
        private readonly ShelfRepository $shelfRepository,
        private readonly EreaderEmailRepository $ereaderEmailRepository,
        private readonly EntityManagerInterface $manager,
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator,
        private readonly Libraries $libraries,
    ) {
    }

    #[Route('/{book}/{slug}', name: 'app_book')]
    public function index(Book $book, string $slug): Response
    {
        if ($slug !== $book->getSlug()) {
            return $this->redirectToRoute('app_book', [
                'book' => $book->getId(),
                'slug' => $book->getSlug(),
            ], 301);
        }

        if (!$this->isGranted(BookVoter::VIEW, $book)) {
            $this->addFlash('danger', 'You are not allowed to view this book');

            return $this->redirectToRoute('app_dashboard', [
                'book' => $book->getId(),
                'slug' => $book->getSlug(),
            ], 301);
        }

        /** @var User $user */
        $user = $this->getUser();

        $form = $this->createFormBuilder(options: ['label_translation_prefix' => 'book.form.'])
            ->setAction($this->generateUrl('app_book_delete', [
                'id' => $book->getId(),
            ]))
            ->setMethod(Request::METHOD_POST)
            ->add('delete', SubmitType::class)
            ->getForm();

        $serie = [];
        $serieMax = 0;
        if ($book->getSerie() !== null) {
            $booksInSerie = $this->bookRepository->findBySerie($book->getSerie());
            foreach ($booksInSerie as $bookInSerie) {
                $index = $bookInSerie->getSerieIndex();
                if ($index === 0.0 || floor($index ?? 0.0) !== $index) {
                    $index = '?';
                }
                $index = (string) $index;
                $serie[$index] ??= [];
                $serie[$index][] = $bookInSerie;
            }
            $keys = array_filter(array_keys($serie), is_numeric(...));

            if ($keys !== []) {
                $serieMax = max($keys);
            }
        }

        $similar = $this->similarBooks->find($book, $user);

        $calculatedPath = $this->fileSystemManager->getCalculatedFilePath($book).$this->fileSystemManager->getCalculatedFileName($book);

        $interaction = $book->getLastInteraction($user);

        $ereaderEmails = $this->ereaderEmailRepository->findAllByUser($user);

        return $this->render('book/index.html.twig', [
            'book' => $book,
            'shelves' => $this->shelfRepository->findManualShelvesForUser($user),
            'serie' => $serie,
            'serieMax' => $serieMax,
            'similar' => $similar,
            'interaction' => $interaction,
            'form' => $form->createView(),
            'calculatedPath' => $calculatedPath,
            'needsRelocation' => $this->fileSystemManager->needsRelocation($book),
            'library' => $this->libraries->of($book),
            'libraries' => $this->isGranted(RelocationVoter::RELOCATE, $book) ? $this->libraries->targets() : [],
            'ereader_emails' => $ereaderEmails,
        ]);
    }

    #[Route('/{book}/{slug}/read', name: 'app_book_read')]
    public function read(
        Request $request,
        Book $book,
        string $slug,
    ): Response {
        set_time_limit(120);
        if ($slug !== $book->getSlug()) {
            return $this->redirectToRoute('app_book', [
                'book' => $book->getId(),
                'slug' => $book->getSlug(),
            ], 301);
        }

        if (!$this->isGranted(BookVoter::VIEW, $book)) {
            $this->addFlash('danger', 'You are not allowed to view this book');

            return $this->redirectToRoute('app_dashboard', [], 301);
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            $this->addFlash('danger', 'You need to be logged in to read books');
            throw $this->createAccessDeniedException();
        }

        switch ($book->getExtension()) {
            case 'epub':
            case 'mobi':
                if ($request->isMethod('POST') && $request->headers->get('Content-Type') === 'application/json') {
                    return $this->updateProgression($request, $book, $user);
                }

                $cspNonce = base64_encode(random_bytes(16));
                $response = $this->render('book/reader-files-epub.html.twig', [
                    'cspNonce' => $cspNonce,
                    'book' => $book,
                    'next' => $this->nextInSerie($book, $user),
                    'percent' => $this->bookProgressionService->getProgression($book, $user),
                    'file' => $this->generateUrl('app_book_file', ['book' => $book->getId(), 'slug' => $book->getSlug()]),
                    'backUrl' => $this->generateUrl('app_book', [
                        'book' => $book->getId(),
                        'slug' => $book->getSlug(),
                    ]),
                ]);
                // foliate-js displays the book in an iframe that has the origin and the policy of this page: without
                // the policy, scripts in the book would run as the user. 'strict-dynamic' lets the scripts of the page
                // import the others (the import map loads the stylesheets with data: URLs, never allow those directly)
                $response->headers->set('Content-Security-Policy', sprintf("script-src 'nonce-%s' 'strict-dynamic'; object-src 'none'; base-uri 'self'", $cspNonce));

                return $response;
            case 'pdf':
            case 'cbr':
            case 'cbz':
                $pageCount = count($this->readerPages->pages($book));
                break;
            default:
                $this->addFlash('danger', 'Unsupported book format: '.$book->getExtension());

                return $this->redirectToRoute('app_book', [
                    'book' => $book->getId(),
                    'slug' => $book->getSlug(),
                ]);
        }

        if ($book->getPageNumber() !== $pageCount) {
            $book->setPageNumber($pageCount);
            $this->manager->flush();
        }

        // The reader saves the page in the background
        if ($request->isMethod('POST') && $request->headers->get('Content-Type') === 'application/json') {
            return $this->savePage($request, $book, $user, $pageCount);
        }

        $interaction = $book->getLastInteraction($user);
        $page = $request->query->getInt('page', $interaction?->getReadPages() ?? 1);
        $page = min(max(1, $page), max(1, $pageCount));
        $next = $this->nextInSerie($book, $user);

        return $this->render('book/reader-files.html.twig', [
            'book' => $book,
            'page' => $page,
            'pages' => array_map(fn (int $number): string => $this->generateUrl('app_book_page', ['book' => $book->getId(), 'page' => $number]), range(1, max(1, $pageCount))),
            'finished' => $interaction?->getReadStatus() === ReadStatus::Finished,
            'next' => $next,
        ]);
    }

    /**
     * The file itself, for the reader in the browser.
     */
    #[Route('/{book}/{slug}/file', name: 'app_book_file', methods: ['GET'])]
    public function sendFile(Book $book): Response
    {
        $this->denyAccessUnlessGranted(BookVoter::VIEW, $book);

        return BookFileResponse::create($book, $this->fileSystemManager->getBookFile($book), HeaderUtils::DISPOSITION_INLINE);
    }

    /**
     * A page of a comic or PDF for the reader, extracted on the first request (see ReaderPages).
     */
    #[Route('/{book}/pages/{page}', name: 'app_book_page', requirements: ['page' => '\\d+'], methods: ['GET'])]
    public function page(Book $book, int $page): Response
    {
        if (!$this->isGranted(BookVoter::VIEW, $book)) {
            throw $this->createAccessDeniedException();
        }
        $file = $this->readerPages->page($book, $page);
        if ($file === null) {
            throw $this->createNotFoundException('No such page');
        }

        $response = new BinaryFileResponse($file['path'], headers: ['Content-Type' => $file['mimeType']], autoEtag: true, autoLastModified: true);
        // Private: pages are only for the users allowed to see the book
        $response->setPrivate();
        $response->setMaxAge(7 * 24 * 3600);

        return $response;
    }

    /**
     * The comic reader shows a page: the reading goes on, and ends on the last page.
     */
    private function savePage(Request $request, Book $book, User $user, int $total): JsonResponse
    {
        try {
            /** @var array{page?: int|string} $json */
            $json = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new BadRequestException('Invalid json', 0, $e);
        }
        $page = (int) ($json['page'] ?? 0);
        if ($page < 1 || $page > max(1, $total)) {
            throw new BadRequestException('Invalid page');
        }

        $interaction = $book->getLastInteraction($user);
        if (!$interaction instanceof BookInteraction) {
            $interaction = new BookInteraction();
            $interaction->setBook($book);
            $interaction->setUser($user);
            $book->addBookInteraction($interaction);
            $this->manager->persist($interaction);
        }

        $finishedNow = false;
        if ($interaction->getReadStatus() !== ReadStatus::Finished) {
            if ($page > ($interaction->getReadPages() ?? 0)) {
                $interaction->setReadPages($page);
            }
            $interaction->setReadStatus(ReadStatus::Started);
            if ($page === $total) {
                $interaction->setReadStatus(ReadStatus::Finished);
                $interaction->setFinishedDate(new \DateTimeImmutable());
                $this->seriesReadingListService->queueNextInSerie($book, $user);
                $finishedNow = true;
            }
        }
        $this->manager->flush();

        return new JsonResponse(['page' => $page, 'finished' => $interaction->getReadStatus() === ReadStatus::Finished, 'finishedNow' => $finishedNow]);
    }

    /**
     * The next volume of the series to offer at the end of a book.
     */
    private function nextInSerie(Book $book, User $user): ?Book
    {
        if ($book->getSerie() === null || $book->getSerieIndex() === null) {
            return null;
        }
        foreach ($this->bookRepository->findNextInSerie($book->getSerie(), $book->getSerieIndex(), $user) as $candidate) {
            return $candidate;
        }

        return null;
    }

    #[Route('/extract-cover/{id}/fromFile', name: 'app_extractCover', methods: ['POST'])]
    public function extractCover(Request $request, Book $book): Response
    {
        if (!$this->isGranted(BookVoter::EDIT, $book) || !$this->isCsrfTokenValid('extract_cover'.$book->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('danger', 'You are not allowed to edit this book');

            return $this->redirectToRoute('app_book', [
                'book' => $book->getId(),
                'slug' => $book->getSlug(),
            ], 301);
        }

        $book = $this->fileSystemManager->extractCover($book);

        $this->entityManager->flush();

        $referer = $request->headers->get('referer');

        if ($referer !== null) {
            return $this->redirect($referer);
        }

        return $this->redirectToRoute('app_book', [
            'book' => $book->getId(),
            'slug' => $book->getSlug(),
        ], 301);
    }

    #[Route('/delete/{id}/now', name: 'app_book_delete', methods: ['POST'])]
    public function deleteBook(int $id): Response
    {
        /** @var Book $book */
        $book = $this->entityManager->getRepository(Book::class)->find($id);

        if (!$this->isGranted(BookVoter::EDIT, $book)) {
            $this->addFlash('danger', 'You are not allowed to delete this book');

            return $this->redirectToRoute('app_book', [
                'book' => $book->getId(),
                'slug' => $book->getSlug(),
            ], 301);
        }

        $this->fileSystemManager->deleteBookFiles($book);

        $this->entityManager->remove($book);

        $this->entityManager->flush();

        $this->addFlash('success', 'Book deleted');

        return $this->redirectToRoute('app_allbooks');
    }

    #[Route('/new/consume/upload', name: 'app_book_upload_consume')]
    public function upload(Request $request): Response
    {
        if (!$this->isGranted('ROLE_ADMIN')) {
            $this->addFlash('danger', 'You are not allowed to add books');

            return $this->redirectToRoute('app_dashboard');
        }

        $form = $this->createFormBuilder(options: ['label_translation_prefix' => 'upload.form.'])
            ->setMethod(Request::METHOD_POST)
            ->add('file', FileType::class, [
                'label' => 'Book',
                'required' => false,
                'multiple' => true,
                'attr' => [
                    'accept' => '.epub,.pdf,.mobi,.cbr,.cbz',
                ],
            ])
            ->add('submit', SubmitType::class, [
                'label' => 'Upload',
            ])
            ->getForm()
        ;
        $limits = UploadLimits::fromIni();
        // Over post_max_size, PHP drops the whole request body: the form arrives empty
        if ($request->isMethod(Request::METHOD_POST) && $request->request->all() === [] && $request->files->all() === [] && $request->server->getInt('CONTENT_LENGTH') > 0) {
            $this->addFlash('danger', $this->translator->trans('upload.too-large', ['limit' => $limits->postMaxSize]));

            return $this->redirectToRoute('app_book_upload_consume');
        }

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array<int, UploadedFile> $files */
            $files = (array) $form->get('file')->getData();
            if ($files !== []) {
                try {
                    $this->fileSystemManager->uploadFilesToConsumeDirectory($files);
                } catch (\InvalidArgumentException $e) {
                    $this->addFlash('danger', $e->getMessage());

                    return $this->redirectToRoute('app_book_upload_consume');
                }

                return $this->redirectToRoute('app_book_consume');
            }
        }

        return $this->render('book/upload.html.twig', [
            'form' => $form->createView(),
            'limits' => $limits,
        ]);
    }

    #[Route('/new/consume/files', name: 'app_book_consume')]
    public function consume(Request $request): Response
    {
        if (!$this->isGranted('ROLE_ADMIN')) {
            $this->addFlash('danger', 'You are not allowed to add books');

            return $this->redirectToRoute('app_dashboard');
        }

        $bookFiles = $this->fileSystemManager->getConsumeFiles();

        // Sort book files by folder path first, then by filename
        uasort($bookFiles, static fn (\SplFileInfo $a, \SplFileInfo $b): int => [$a->getPath(), $a->getFilename()] <=> [$b->getPath(), $b->getFilename()]);

        // Consuming and deleting change files: POST with a CSRF token only
        $consume = $delete = '';
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('consume_action', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token');
            }
            $consume = $request->request->getString('consume');
            $delete = $request->request->getString('delete');
        }

        if ($consume !== '') {
            set_time_limit(0);
            $library = $this->chosenLibrary($request);
            $file = $bookFiles[$consume] ?? null;
            if ($file !== null) {
                try {
                    $book = $this->bookManager->import($file, $library);
                    $this->addFlash('success', $this->translator->trans('library.book-added', ['title' => $book->getDisplayTitle(), 'library' => $this->libraries->of($book)->getName()]));
                } catch (BookAlreadyAdded|StorageException $e) {
                    $this->addFlash('danger', $file->getFilename().': '.$e->getMessage());
                }
            }

            // The next books often go to the same library
            return $this->redirectToRoute('app_book_consume', $library?->getId() === null ? [] : ['library' => $library->getId()]);
        }

        if ($delete !== '') {
            $file = $bookFiles[$delete] ?? null;
            if ($file !== null) {
                unlink($file->getPathname());
                $this->addFlash('success', 'Book '.$file->getFilename().' deleted');
            }

            return $this->redirectToRoute('app_book_consume');
        }

        return $this->render('book/consume.html.twig', [
            'books' => $bookFiles,
            'consumeDirectory' => $this->fileSystemManager->getConsumeDirectory(),
            'libraries' => $this->libraries->targets(),
            'selected' => $request->query->getInt('library', (int) $this->libraries->default()->getId()),
        ]);
    }

    #[Route('/relocate/{id}/files', name: 'app_book_relocate', methods: ['POST'])]
    public function relocate(Request $request, Book $book): Response
    {
        if (!$this->isGranted(RelocationVoter::RELOCATE, $book)) {
            throw $this->createAccessDeniedException('Book relocation is not allowed');
        }
        if (!$this->isCsrfTokenValid('relocate'.$book->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }

        try {
            $book = $this->fileSystemManager->renameFiles($book);
            $this->entityManager->persist($book);
            $this->entityManager->flush();
            $this->addFlash('success', 'Book relocated.');
        } catch (\Exception $e) {
            $this->addFlash('danger', 'Error during relocation: '.$e->getMessage());
        }

        // Back to the page of the button (only on this site), the book otherwise
        $referer = (string) $request->headers->get('referer');
        if (str_starts_with($referer, $request->getSchemeAndHttpHost().'/')) {
            return $this->redirect($referer);
        }

        return $this->redirectToRoute('app_book', ['book' => $book->getId(), 'slug' => $book->getSlug()]);
    }

    #[Route('/library/{id}/move', name: 'app_book_move_library', methods: ['POST'])]
    public function moveToLibrary(Request $request, Book $book, LibraryMover $mover): Response
    {
        if (!$this->isGranted(RelocationVoter::RELOCATE, $book)) {
            throw $this->createAccessDeniedException('Book relocation is not allowed');
        }
        if (!$this->isCsrfTokenValid('move_library'.$book->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }

        set_time_limit(0);
        $library = $this->chosenLibrary($request) ?? throw $this->createNotFoundException('No such library');
        try {
            $mover->move($book, $library);
            $this->addFlash('success', $this->translator->trans('library.book-moved', ['library' => $library->getName()]));
        } catch (BookFileNotFound|StorageException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('app_book', ['book' => $book->getId(), 'slug' => $book->getSlug()]);
    }

    /**
     * The library chosen in a form, null when there was no choice.
     */
    private function chosenLibrary(Request $request): ?Library
    {
        $id = $request->getPayload()->getInt('library');
        if ($id === 0) {
            return null;
        }
        foreach ($this->libraries->targets() as $library) {
            if ($library->getId() === $id) {
                return $library;
            }
        }
        throw $this->createNotFoundException('Books cannot be added to this library');
    }

    private function updateProgression(Request $request, Book $book, User $user): JsonResponse
    {
        try {
            /** @var array{percent?:string|float, cfi?:string} $json */
            $json = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new BadRequestException('Invalid percent in json', 0, $e);
        }
        $percent = $json['percent'] ?? null;
        $percent = $percent === null ? null : floatval((string) $percent);

        if ($percent !== null && $percent <= 1.0 && $percent >= 0) {
            $this->bookProgressionService->setProgression($book, $user, $percent)
                ->flush();

            return new JsonResponse([
                'percent' => $percent,
            ]);
        }
        throw new BadRequestException('Invalid percent in json: '.json_encode($json));
    }

    #[Route('/{book}/{slug}/download', name: 'app_book_download')]
    public function download(Book $book, string $slug): Response
    {
        if ($slug !== $book->getSlug()) {
            return $this->redirectToRoute('app_book_download', [
                'book' => $book->getId(),
                'slug' => $book->getSlug(),
            ], 301);
        }

        if (!$this->isGranted(BookVoter::VIEW, $book)) {
            $this->addFlash('danger', 'You are not allowed to download this book');

            return $this->redirectToRoute('app_dashboard', [], 301);
        }

        try {
            $bookPath = $this->fileSystemManager->getBookFile($book)->getPathname();
        } catch (BookFileNotFound) {
            $this->addFlash('danger', 'Book file not found');

            return $this->redirectToRoute('app_book', [
                'book' => $book->getId(),
                'slug' => $book->getSlug(),
            ]);
        }

        $deleteAfterSend = false;
        $fileToStream = $bookPath;

        // For EPUB files, embed metadata from database when enabled
        if (strtolower($book->getExtension()) === 'epub') {
            try {
                $embeddedPath = $this->epubMetadataService->embedMetadata($book, $bookPath);
                $fileToStream = $embeddedPath;
                $deleteAfterSend = $embeddedPath !== $bookPath;
            } catch (\Exception) {
                // If metadata embedding fails, fall back to original file
                $fileToStream = $bookPath;
            }
        }

        return BookFileResponse::create($book, new \SplFileInfo($fileToStream), HeaderUtils::DISPOSITION_ATTACHMENT)->deleteFileAfterSend($deleteAfterSend);
    }

    #[Route('/{book}/{slug}/send-to-ereader/{ereaderEmail}', name: 'app_book_send_to_ereader', methods: ['POST'])]
    public function sendToEreader(
        Book $book,
        string $slug,
        EreaderEmail $ereaderEmail,
    ): Response {
        if ($slug !== $book->getSlug()) {
            return $this->redirectToRoute('app_book', [
                'book' => $book->getId(),
                'slug' => $book->getSlug(),
            ], 301);
        }

        if (!$this->isGranted(BookVoter::VIEW, $book)) {
            $this->addFlash('danger', 'You are not allowed to send this book');

            return $this->redirectToRoute('app_book', [
                'book' => $book->getId(),
                'slug' => $book->getSlug(),
            ], 301);
        }

        // Verify the ereader email belongs to the current user
        if ($ereaderEmail->getUser() !== $this->getUser()) {
            $this->addFlash('danger', 'You are not allowed to use this e-reader email');

            return $this->redirectToRoute('app_book', [
                'book' => $book->getId(),
                'slug' => $book->getSlug(),
            ], 301);
        }

        try {
            $bookPath = $this->fileSystemManager->getBookFile($book)->getPathname();
        } catch (BookFileNotFound) {
            $this->addFlash('danger', 'Book file not found');

            return $this->redirectToRoute('app_book', ['book' => $book->getId(), 'slug' => $book->getSlug()]);
        }

        // For EPUB files, embed metadata from database when enabled
        $fileToSend = $bookPath;
        if (strtolower($book->getExtension()) === 'epub') {
            try {
                $fileToSend = $this->epubMetadataService->embedMetadata($book, $bookPath);
            } catch (\Exception) {
                // If metadata embedding fails, fall back to original file
            }
        }
        $deleteAfterSend = $fileToSend !== $bookPath;

        try {
            set_time_limit(0);
            $this->ereaderEmailService->sendBook($book, $ereaderEmail, $fileToSend);

            if ($deleteAfterSend && file_exists($fileToSend)) {
                unlink($fileToSend);
            }

            $this->addFlash('success', sprintf('Book sent successfully to %s', $ereaderEmail->getName()));

            return $this->redirectToRoute('app_book', [
                'book' => $book->getId(),
                'slug' => $book->getSlug(),
            ], 301);
        } catch (\RuntimeException $e) {
            if ($deleteAfterSend && file_exists($fileToSend)) {
                unlink($fileToSend);
            }

            $this->addFlash('danger', $e->getMessage());

            return $this->redirectToRoute('app_book', [
                'book' => $book->getId(),
                'slug' => $book->getSlug(),
            ], 301);
        }
    }
}
