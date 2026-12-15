<?php

namespace App\Twig\Components;

use App\Entity\Book;
use App\Security\Voter\BookVoter;
use App\Service\BookFileSystemManagerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\ValidatableComponentTrait;

#[AsLiveComponent()]
class UploadBookPicture extends AbstractController
{
    use DefaultActionTrait;
    use ValidatableComponentTrait;
    use ComponentToolsTrait;

    #[LiveProp()]
    public Book $book;

    public ?string $flashMessage = null;

    public function __construct(private readonly LoggerInterface $logger, private readonly BookFileSystemManagerInterface $fileSystemManager, private readonly EntityManagerInterface $entityManager)
    {
    }

    #[LiveAction]
    public function uploadFiles(Request $request): ?Response
    {
        $this->denyAccessUnlessGranted(BookVoter::EDIT, $this->book);

        /** @var ?UploadedFile $symfonyFile */
        $symfonyFile = $request->files->getIterator()->current();

        if (null === $symfonyFile) {
            $this->flashMessage = 'book.cover.no-file';

            return null;
        }

        if (UPLOAD_ERR_OK === $symfonyFile->getError()) {
            $this->logger->info('uploading file '.$symfonyFile->getClientOriginalName());

            $book = $this->fileSystemManager->uploadBookCover($symfonyFile, $this->book);
            $this->logger->info('save book ', ['path' => $book->getImagePath(), 'filename' => $book->getImageFilename()]);

            $this->entityManager->persist($book);
            $this->entityManager->flush();
            $this->addFlash('success', 'book.cover.uploaded');

            // Reload the page so that the new cover shows everywhere on it
            return $this->redirectToRoute('app_book', ['book' => $this->book->getId(), 'slug' => $this->book->getSlug()]);
        }
        $this->logger->info('Error in file ', ['error' => $symfonyFile->getErrorMessage()]);

        $this->flashMessage = $symfonyFile->getErrorMessage();

        return null;
    }
}
