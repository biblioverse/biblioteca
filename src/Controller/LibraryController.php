<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Book;
use App\Entity\Library;
use App\Form\LibraryType;
use App\Library\FolderBrowser;
use App\Library\Libraries;
use App\Library\LibraryValidator;
use App\Library\NamingFormat;
use App\Library\SecretCipher;
use App\Library\Storage\StorageException;
use App\Repository\LibraryRepository;
use App\Repository\UserRepository;
use App\Service\BookFiles\Relocation;
use App\Service\BookFileSystemManagerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admins manage the places where the books are stored.
 */
#[Route('/libraries')]
#[IsGranted('ROLE_ADMIN')]
class LibraryController extends AbstractController
{
    public function __construct(
        private readonly Libraries $libraries,
        private readonly LibraryRepository $repository,
        private readonly LibraryValidator $validator,
        private readonly SecretCipher $cipher,
        private readonly BookFileSystemManagerInterface $fileSystemManager,
        private readonly EntityManagerInterface $entityManager,
        private readonly Relocation $relocation,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: 'app_libraries', methods: ['GET'])]
    public function index(): Response
    {
        $libraries = $this->libraries->all();

        return $this->render('library/index.html.twig', [
            'libraries' => $libraries,
            'counts' => $this->repository->countBooks(),
            'examples' => array_map($this->examples(...), $libraries),
            'targets' => $this->libraries->targets(),
            'booksDirectory' => $this->fileSystemManager->getBooksDirectory(),
        ]);
    }

    #[Route('/new', name: 'app_library_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        // The first library is the default one
        return $this->edit($request, (new Library())->setDefaultLibrary(!$this->repository->findDefault() instanceof Library));
    }

    #[Route('/{id}/edit', name: 'app_library_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, Library $library): Response
    {
        $form = $this->createForm(LibraryType::class, $library);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->encryptSecret($form, $library);
            $this->addErrors($form, $this->validator->errors($library));
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->persist($library);
            $this->entityManager->flush();
            // Other formats or another place: other books to move
            $this->relocation->forget();
            $this->addFlash('success', $this->translator->trans('library.saved', ['library' => $library->getName()]));

            return $this->redirectToRoute('app_libraries', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('library/edit.html.twig', [
            'form' => $form,
            'library' => $library,
            'weakSecret' => $this->cipher->isWeak(),
            'placeholders' => NamingFormat::PLACEHOLDERS,
            'booksDirectory' => $this->fileSystemManager->getBooksDirectory(),
        ]);
    }

    /**
     * The folders inside a folder of the server or of the bucket, with the settings of the form, saved or not.
     */
    #[Route('/folders', name: 'app_library_folders', methods: ['POST'])]
    #[Route('/{id}/folders', name: 'app_library_folders_edit', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function folders(Request $request, FolderBrowser $browser, ?Library $library = null): JsonResponse
    {
        if (!$this->isCsrfTokenValid('library-folders', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }
        // A copy: nothing of it is saved
        $settings = $library instanceof Library ? clone $library : new Library();
        $form = $this->createForm(LibraryType::class, $settings);
        $form->handleRequest($request);
        $this->encryptSecret($form, $settings);
        try {
            return $this->json($browser->browse($settings, $request->getPayload()->getString('folder')));
        } catch (StorageException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    #[Route('/{id}/default', name: 'app_library_default', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function makeDefault(Request $request, Library $library): Response
    {
        $this->checkToken($request, $library);
        if (!in_array($library, $this->libraries->targets(), true)) {
            $this->addFlash('danger', 'library.error.default-read-only');

            return $this->redirectToRoute('app_libraries');
        }
        foreach ($this->libraries->all() as $other) {
            $other->setDefaultLibrary($other === $library);
        }
        $this->entityManager->flush();

        return $this->redirectToRoute('app_libraries');
    }

    /**
     * Only the settings: the folder or the bucket is left as it is.
     */
    #[Route('/{id}/delete', name: 'app_library_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Request $request, Library $library, UserRepository $users): Response
    {
        $this->checkToken($request, $library);
        $error = match (true) {
            $library->isDefaultLibrary() => 'library.error.delete-default',
            ($this->repository->countBooks()[(int) $library->getId()] ?? 0) > 0 => 'library.error.delete-books',
            // Without it, they could end up allowed to see every library
            array_any($users->findAll(), static fn ($user): bool => in_array($library->getId(), $user->getAllowedLibraries(), true)) => 'library.error.delete-users',
            default => null,
        };
        if ($error !== null) {
            $this->addFlash('danger', $error);

            return $this->redirectToRoute('app_libraries');
        }
        $this->entityManager->remove($library);
        $this->entityManager->flush();
        $this->addFlash('success', $this->translator->trans('library.deleted', ['library' => $library->getName()]));

        return $this->redirectToRoute('app_libraries');
    }

    /**
     * Left empty, the key saved stays.
     *
     * @param FormInterface<Library> $form
     */
    private function encryptSecret(FormInterface $form, Library $library): void
    {
        $secret = $form->get('plainSecretKey')->getData();
        if (is_string($secret) && $secret !== '') {
            $library->setSecretKey($this->cipher->encrypt($secret));
        }
    }

    /**
     * @param FormInterface<Library> $form
     * @param array<string, string> $errors
     */
    private function addErrors(FormInterface $form, array $errors): void
    {
        foreach ($errors as $field => $message) {
            ($field === '' ? $form : $form->get($field))->addError(new FormError($message));
        }
    }

    private function checkToken(Request $request, Library $library): void
    {
        if (!$this->isCsrfTokenValid('library'.$library->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }
    }

    /**
     * Where the library puts a book alone, and one of a series.
     *
     * @return list<string>
     */
    private function examples(Library $library): array
    {
        $alone = new Book();
        $alone->setTitle('The Stranger');
        $alone->setAuthors(['Albert Camus']);
        $volume = new Book();
        $volume->setTitle('Children of Dune');
        $volume->setAuthors(['Frank Herbert']);
        $volume->setSerie('Dune');
        $volume->setSerieIndex(3);

        return array_map(function (Book $book) use ($library): string {
            $book->setExtension('epub');

            return $this->fileSystemManager->getCalculatedFilePath($book, $library).$this->fileSystemManager->getCalculatedFileName($book, $library);
        }, [$alone, $volume]);
    }
}
