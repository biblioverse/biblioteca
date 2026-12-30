<?php

declare(strict_types=1);

namespace App\Library;

use App\Entity\Library;
use App\Library\Storage\LocalStorage;
use App\Library\Storage\StorageException;
use App\Library\Storage\StorageType;
use Symfony\Component\Filesystem\Path;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The folders of the server, or of a bucket, to choose the one of a library.
 */
final readonly class FolderBrowser
{
    /** Not real folders */
    private const array HIDDEN = ['/proc', '/sys', '/dev'];

    public function __construct(private StorageFactory $factory, private LibraryValidator $validator, private TranslatorInterface $translator)
    {
    }

    /**
     * @param Library $settings of the library being edited, maybe not saved yet: the bucket and its keys
     *
     * @return array{path: string, parent: ?string, usable: bool, folders: list<array{name: string, path: string}>} paths as the settings of the library have them
     *
     * @throws StorageException
     */
    public function browse(Library $settings, string $folder): array
    {
        if ($settings->getType() === StorageType::Local) {
            return $this->browseServer($folder);
        }
        if ($settings->getBucket() === null || $settings->getAccessKey() === null || $settings->getSecretKey() === null) {
            throw new StorageException($this->translator->trans('library.folders.bucket-first'));
        }

        $path = trim($folder, '/');
        // From the root of the bucket, whatever the folder set until now
        $storage = $this->factory->create((clone $settings)->setPath(''));

        return [
            'path' => $path,
            'parent' => $path === '' ? null : trim(dirname('/'.$path), '/'),
            'usable' => true,
            'folders' => self::entries($path === '' ? '' : $path.'/', $storage->folders($path)),
        ];
    }

    /**
     * @return array{path: string, parent: ?string, usable: bool, folders: list<array{name: string, path: string}>}
     */
    private function browseServer(string $folder): array
    {
        $path = Path::canonicalize('/'.ltrim($folder, '/'));
        // A path with a typo opens the closest folder
        while ($path !== '/' && !is_dir($path)) {
            $path = dirname($path);
        }

        return [
            'path' => $path,
            'parent' => $path === '/' ? null : dirname($path),
            'usable' => !$this->validator->isInsideApp($path),
            'folders' => array_values(array_filter(
                self::entries(rtrim($path, '/').'/', (new LocalStorage('/'))->folders($path)),
                static fn (array $entry): bool => !in_array($entry['path'], self::HIDDEN, true),
            )),
        ];
    }

    /**
     * @param list<string> $names
     *
     * @return list<array{name: string, path: string}>
     */
    private static function entries(string $prefix, array $names): array
    {
        return array_map(static fn (string $name): array => ['name' => $name, 'path' => $prefix.$name], $names);
    }
}
