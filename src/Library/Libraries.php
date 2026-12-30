<?php

declare(strict_types=1);

namespace App\Library;

use App\Entity\Book;
use App\Entity\Library;
use App\Entity\User;
use App\Library\Storage\LibraryStorage;
use App\Library\Storage\StorageException;
use App\Repository\LibraryRepository;

/**
 * The libraries, their storages and where they are relative to each other.
 */
class Libraries
{
    /** @var \WeakMap<Library, LibraryStorage> */
    private \WeakMap $storages;

    private ?Library $fallback = null;

    public function __construct(private readonly LibraryRepository $repository, private readonly StorageFactory $factory)
    {
        $this->storages = new \WeakMap();
    }

    /**
     * @return list<Library> the default one first
     */
    public function all(): array
    {
        return $this->repository->findSorted();
    }

    /**
     * The libraries whose books the user may see (BookAccess), and so their names.
     *
     * @return list<Library> the default one first
     */
    public function visibleTo(?User $user): array
    {
        $allowed = $user?->getAllowedLibraries() ?? [];

        return $allowed === [] ? $this->all() : array_values(array_filter($this->all(), static fn (Library $library): bool => in_array($library->getId(), $allowed, true)));
    }

    /**
     * The library new books go to. Without any library in the database, the books folder of the app.
     */
    public function default(): Library
    {
        return $this->repository->findDefault() ?? $this->fallback ??= (new Library())->setName('Books')->setDefaultLibrary(true);
    }

    public function of(Book $book): Library
    {
        return $book->getLibrary() ?? $this->default();
    }

    public function get(int $id): ?Library
    {
        return $this->repository->find($id);
    }

    /**
     * By id or name, for the commands.
     */
    public function find(string $idOrName): ?Library
    {
        return $this->repository->findOneBy(['name' => $idOrName]) ?? (ctype_digit($idOrName) ? $this->get((int) $idOrName) : null);
    }

    /**
     * @throws StorageException
     */
    public function storage(Library $library): LibraryStorage
    {
        return $this->storages[$library] ??= $this->factory->create($library);
    }

    /**
     * Where a file is, whatever the library: two libraries can share a folder.
     */
    public function locate(Library $library, string $path): string
    {
        return $this->factory->location($library).ltrim($path, '/');
    }

    /**
     * The folders of this library that are other libraries ("comics/").
     *
     * @return list<string>
     */
    public function nested(Library $library): array
    {
        $location = $this->factory->location($library);
        $nested = [];
        foreach ($this->all() as $other) {
            $otherLocation = $this->factory->location($other);
            if ($other !== $library && $otherLocation !== $location && str_starts_with($otherLocation, $location)) {
                $nested[] = substr($otherLocation, strlen($location));
            }
        }

        return $nested;
    }

    /**
     * The paths a file of this library has in the libraries around it: books added before this library was created.
     *
     * @return list<array{library: Library, path: string}>
     */
    public function pathsInParents(Library $library, string $path): array
    {
        $location = $this->factory->location($library);
        $paths = [];
        foreach ($this->all() as $other) {
            $otherLocation = $this->factory->location($other);
            if ($other !== $library && $otherLocation !== $location && str_starts_with($location, $otherLocation)) {
                $paths[] = ['library' => $other, 'path' => substr($location, strlen($otherLocation)).$path];
            }
        }

        return $paths;
    }

    /**
     * The library containing a file of this server, the innermost one.
     *
     * @return array{library: Library, path: string}|null
     */
    public function containing(string $file): ?array
    {
        $file = 'file://'.StorageFactory::realPath($file);
        $found = null;
        $length = 0;
        foreach ($this->all() as $library) {
            $location = $this->factory->location($library);
            if (str_starts_with($file, $location) && strlen($location) > $length) {
                $length = strlen($location);
                $found = ['library' => $library, 'path' => substr($file, $length)];
            }
        }

        return $found;
    }

    /**
     * The libraries new files can be put in.
     *
     * @return list<Library> the default one first
     */
    public function targets(): array
    {
        $all = $this->all();

        return $all === [] ? [$this->default()] : array_values(array_filter($all, static fn (Library $library): bool => $library->isRelocation() || $library->isBuiltIn()));
    }

    /**
     * Another library with exactly the same location.
     */
    public function sameLocation(Library $library): ?Library
    {
        foreach ($this->all() as $other) {
            if ($other !== $library && $this->factory->location($other) === $this->factory->location($library)) {
                return $other;
            }
        }

        return null;
    }
}
