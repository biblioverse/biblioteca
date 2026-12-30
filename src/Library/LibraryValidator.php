<?php

declare(strict_types=1);

namespace App\Library;

use App\Entity\Library;
use App\Library\Storage\StorageException;
use App\Library\Storage\StorageType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Checks the settings of a library before they are saved, down to reading and writing in its folder or bucket.
 */
class LibraryValidator
{
    public function __construct(
        private readonly Libraries $libraries,
        private readonly StorageFactory $factory,
        private readonly TranslatorInterface $translator,
        #[Autowire(param: 'kernel.project_dir')]
        private readonly string $projectDirectory,
        #[Autowire(param: 'app.books_directory')]
        private readonly string $booksDirectory,
    ) {
    }

    /**
     * @return array<string, string> messages by field of the form, "" for the whole form
     */
    public function errors(Library $library): array
    {
        $errors = [];
        foreach (['folderFormat' => $library->getFolderFormat(), 'fileFormat' => $library->getFileFormat(), 'serieFolderFormat' => $library->getSerieFolderFormat(), 'serieFileFormat' => $library->getSerieFileFormat()] as $field => $format) {
            $unknown = NamingFormat::unknownPlaceholders((string) $format);
            if ($unknown !== []) {
                $errors[$field] = $this->translator->trans('library.error.placeholder', ['placeholders' => implode(', ', $unknown)]);
            }
        }
        if ($library->isDefaultLibrary() && !$library->isRelocation() && !$library->isBuiltIn()) {
            $errors['relocation'] = $this->translator->trans('library.error.default-read-only');
        }

        if ($library->getType() === StorageType::Local) {
            if (!$library->isBuiltIn() && (!str_starts_with($library->getPath(), '/') || $this->isInsideApp($library->getPath()))) {
                $errors['path'] = $this->translator->trans('library.error.path');
            }
        } else {
            foreach (['bucket' => $library->getBucket(), 'accessKey' => $library->getAccessKey(), 'plainSecretKey' => $library->getSecretKey()] as $field => $value) {
                if ($value === null) {
                    $errors[$field] = $this->translator->trans('library.error.required');
                }
            }
        }
        if ($errors !== []) {
            return $errors;
        }

        $same = $this->libraries->sameLocation($library);
        if ($same instanceof Library) {
            return ['path' => $this->translator->trans('library.error.same-location', ['library' => $same->getName()])];
        }
        try {
            $this->factory->create($library)->check($library->isRelocation());
        } catch (StorageException $e) {
            return ['' => $e->getMessage()];
        }

        return [];
    }

    /**
     * The code and the private files of the app are no place for books, only its books folder is.
     */
    public function isInsideApp(string $path): bool
    {
        $folder = StorageFactory::realPath($path).'/';
        $books = StorageFactory::realPath($this->booksDirectory).'/';
        $app = StorageFactory::realPath($this->projectDirectory).'/';

        return !str_starts_with($folder, $books) && (str_starts_with($folder, $app) || str_starts_with($app, $folder));
    }
}
