<?php

declare(strict_types=1);

namespace App\Entity;

use App\Library\Storage\StorageType;
use App\Repository\LibraryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A place where books are stored (a folder of the server or an S3 bucket), with its own naming formats.
 */
#[ORM\Entity(repositoryClass: LibraryRepository::class)]
#[UniqueEntity('name')]
class Library implements \Stringable
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[ORM\Column(length: 255, unique: true)]
    private string $name = '';

    #[ORM\Column(length: 20, enumType: StorageType::class)]
    private StorageType $type = StorageType::Local;

    /**
     * Local: absolute path of the folder, empty for the books folder of the app (public/books). S3: folder in the bucket.
     */
    #[Assert\Length(max: 255)]
    #[ORM\Column(length: 255)]
    private string $path = '';

    /**
     * Address of an S3 compatible server, empty for AWS.
     */
    #[Assert\Length(max: 255)]
    #[Assert\Url(protocols: ['http', 'https'], requireTld: false)]
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $endpoint = null;

    #[Assert\Length(max: 60)]
    #[ORM\Column(length: 60, nullable: true)]
    private ?string $region = null;

    #[Assert\Length(max: 255)]
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $bucket = null;

    #[Assert\Length(max: 255)]
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $accessKey = null;

    /**
     * Encrypted (SecretCipher).
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $secretKey = null;

    /**
     * Whether the bucket is in the path (https://server/bucket) rather than in the host name (https://bucket.server).
     */
    #[ORM\Column(options: ['default' => true])]
    private bool $pathStyle = true;

    /**
     * Naming formats, null for the ones of the .env file (BOOK_FOLDER_NAMING_FORMAT, BOOK_FILE_NAMING_FORMAT).
     */
    #[Assert\Length(max: 255)]
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $folderFormat = null;

    #[Assert\Length(max: 255)]
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $fileFormat = null;

    /**
     * Naming formats of the books in a series, null for the same as the others.
     */
    #[Assert\Length(max: 255)]
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $serieFolderFormat = null;

    #[Assert\Length(max: 255)]
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $serieFileFormat = null;

    /**
     * Whether Biblioteca may move and rename the files of this library.
     */
    #[ORM\Column(options: ['default' => true])]
    private bool $relocation = true;

    /**
     * New books go to this library when no other is chosen. There is always one.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $defaultLibrary = false;

    public function __toString(): string
    {
        return $this->name;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(?string $name): static
    {
        $this->name = trim((string) $name);

        return $this;
    }

    public function getType(): StorageType
    {
        return $this->type;
    }

    public function setType(StorageType $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function isRemote(): bool
    {
        return $this->type !== StorageType::Local;
    }

    /**
     * Whether it is the books folder of the app (public/books), where the consume folder is.
     */
    public function isBuiltIn(): bool
    {
        return $this->type === StorageType::Local && $this->path === '';
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function setPath(?string $path): static
    {
        $this->path = trim((string) $path);

        return $this;
    }

    public function getEndpoint(): ?string
    {
        return $this->endpoint;
    }

    public function setEndpoint(?string $endpoint): static
    {
        $this->endpoint = self::orNull(rtrim((string) $endpoint, '/ '));

        return $this;
    }

    public function getRegion(): ?string
    {
        return $this->region;
    }

    public function setRegion(?string $region): static
    {
        $this->region = self::orNull($region);

        return $this;
    }

    public function getBucket(): ?string
    {
        return $this->bucket;
    }

    public function setBucket(?string $bucket): static
    {
        $this->bucket = self::orNull($bucket);

        return $this;
    }

    public function getAccessKey(): ?string
    {
        return $this->accessKey;
    }

    public function setAccessKey(?string $accessKey): static
    {
        $this->accessKey = self::orNull($accessKey);

        return $this;
    }

    public function getSecretKey(): ?string
    {
        return $this->secretKey;
    }

    /**
     * @param ?string $secretKey encrypted by SecretCipher
     */
    public function setSecretKey(?string $secretKey): static
    {
        $this->secretKey = $secretKey;

        return $this;
    }

    public function isPathStyle(): bool
    {
        return $this->pathStyle;
    }

    public function setPathStyle(bool $pathStyle): static
    {
        $this->pathStyle = $pathStyle;

        return $this;
    }

    public function getFolderFormat(): ?string
    {
        return $this->folderFormat;
    }

    public function setFolderFormat(?string $folderFormat): static
    {
        $this->folderFormat = self::orNull($folderFormat);

        return $this;
    }

    public function getFileFormat(): ?string
    {
        return $this->fileFormat;
    }

    public function setFileFormat(?string $fileFormat): static
    {
        $this->fileFormat = self::orNull($fileFormat);

        return $this;
    }

    public function getSerieFolderFormat(): ?string
    {
        return $this->serieFolderFormat;
    }

    public function setSerieFolderFormat(?string $serieFolderFormat): static
    {
        $this->serieFolderFormat = self::orNull($serieFolderFormat);

        return $this;
    }

    public function getSerieFileFormat(): ?string
    {
        return $this->serieFileFormat;
    }

    public function setSerieFileFormat(?string $serieFileFormat): static
    {
        $this->serieFileFormat = self::orNull($serieFileFormat);

        return $this;
    }

    public function isRelocation(): bool
    {
        return $this->relocation;
    }

    public function setRelocation(bool $relocation): static
    {
        $this->relocation = $relocation;

        return $this;
    }

    public function isDefaultLibrary(): bool
    {
        return $this->defaultLibrary;
    }

    public function setDefaultLibrary(bool $defaultLibrary): static
    {
        $this->defaultLibrary = $defaultLibrary;

        return $this;
    }

    private static function orNull(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
