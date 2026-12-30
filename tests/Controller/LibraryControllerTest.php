<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\Library;
use App\Entity\User;
use App\Library\SecretCipher;
use App\Library\Storage\StorageType;
use App\Library\StorageFactory;
use App\Repository\BookRepository;
use App\Repository\LibraryRepository;
use App\Repository\UserRepository;
use App\Service\BookFileSystemManagerInterface;
use App\Tests\Library\FakeS3;
use App\Tests\TestCaseHelperTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

class LibraryControllerTest extends WebTestCase
{
    use TestCaseHelperTrait;

    private KernelBrowser $client;
    private FakeS3 $s3;
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->s3 = new FakeS3();
        $booksDirectory = static::getContainer()->getParameter('app.books_directory');
        self::assertIsString($booksDirectory);
        static::getContainer()->set(StorageFactory::class, new StorageFactory($this->getService(SecretCipher::class), $booksDirectory, $this->s3->client()));
        $this->dir = sys_get_temp_dir().'/biblioteca-library-controller-'.uniqid();
        (new Filesystem())->mkdir($this->dir);
        $this->client->loginUser($this->user(UserFixture::USER_USERNAME));
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->getEntityManager();
        $em->clear();
        $this->user(UserFixture::CHILD_USERNAME)->setAllowedLibraries([]);
        foreach ($em->getRepository(Book::class)->findBy(['title' => 'zz library controller']) as $book) {
            $em->remove($book);
        }
        foreach ($em->getRepository(Library::class)->findAll() as $library) {
            if ($library->isBuiltIn()) {
                $library->setDefaultLibrary(true)->setName('Books')->setFolderFormat(null);
            } else {
                $em->remove($library);
            }
        }
        $em->flush();
        (new Filesystem())->remove($this->dir);
        parent::tearDown();
    }

    public function testOnlyForAdmins(): void
    {
        $this->client->loginUser($this->user(UserFixture::CHILD_USERNAME));
        foreach (['/libraries', '/libraries/new', '/libraries/'.$this->builtIn()->getId().'/edit'] as $url) {
            $this->client->request(Request::METHOD_GET, $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
    }

    public function testCreatesALocalLibrary(): void
    {
        $this->submit(['name' => 'Comics', 'type' => 'local', 'path' => $this->dir, 'serieFolderFormat' => 'series/{serie}']);
        self::assertResponseRedirects('/libraries');
        $crawler = $this->client->followRedirect();

        $library = $this->library('Comics');
        self::assertFalse($library->isDefaultLibrary());
        self::assertSame($this->dir, $library->getPath());
        self::assertResponseIsSuccessful();
        $card = $crawler->filter('[data-library="'.$library->getId().'"]');
        self::assertStringContainsString('series/dune/', $card->text());
        self::assertSame(['Books', 'Comics'], array_map(strval(...), $this->getService(LibraryRepository::class)->findSorted()));
    }

    public function testRefusesUnusableSettings(): void
    {
        $project = static::getContainer()->getParameter('kernel.project_dir');
        self::assertIsString($project);
        $refused = [
            'a missing folder' => ['path' => $this->dir.'/missing'],
            'a relative path' => ['path' => 'books'],
            'the private files of the app' => ['path' => $project.'/var'],
            'a folder around the app' => ['path' => dirname($project)],
            'the place of another library' => ['path' => ''],
            'an unknown placeholder' => ['path' => $this->dir, 'folderFormat' => '{autor}/{title}'],
            'no name' => ['name' => '', 'path' => $this->dir],
            'the name of another library' => ['name' => 'Books', 'path' => $this->dir],
            'a bucket without keys' => ['type' => 's3', 'bucket' => FakeS3::BUCKET, 'endpoint' => FakeS3::ENDPOINT],
        ];
        foreach ($refused as $reason => $values) {
            $this->submit($values + ['name' => 'Refused', 'type' => 'local']);
            self::assertResponseIsUnprocessable($reason);
        }
        self::assertSame(1, $this->getService(LibraryRepository::class)->count([]));
    }

    public function testTheSecretKeyIsNeverShown(): void
    {
        $settings = ['name' => 'Bucket', 'type' => 's3', 'bucket' => FakeS3::BUCKET, 'endpoint' => FakeS3::ENDPOINT, 'accessKey' => 'access', 'plainSecretKey' => 'very secret'];
        $this->s3->failures = ['GET' => 403];
        $this->submit($settings);
        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains('body', 'AccessDenied');
        self::assertStringNotContainsString('very secret', (string) $this->client->getResponse()->getContent());

        $this->s3->failures = [];
        $this->submit($settings);
        self::assertResponseRedirects('/libraries');
        $library = $this->library('Bucket');
        self::assertSame(StorageType::S3, $library->getType());
        self::assertStringNotContainsString('very secret', (string) $library->getSecretKey());
        self::assertSame('very secret', $this->getService(SecretCipher::class)->decrypt((string) $library->getSecretKey()));

        // Left empty, the key saved stays
        $this->client->request(Request::METHOD_GET, '/libraries/'.$library->getId().'/edit');
        self::assertStringNotContainsString('very secret', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString((string) $library->getSecretKey(), (string) $this->client->getResponse()->getContent());
        $this->submit(['name' => 'Renamed'], '/libraries/'.$library->getId().'/edit');
        self::assertResponseRedirects('/libraries');
        self::assertSame('very secret', $this->getService(SecretCipher::class)->decrypt((string) $this->library('Renamed')->getSecretKey()));
    }

    public function testDefaultAndDeletion(): void
    {
        $this->submit(['name' => 'Comics', 'type' => 'local', 'path' => $this->dir]);
        $id = (int) $this->library('Comics')->getId();
        $builtIn = (int) $this->builtIn()->getId();

        $this->client->request(Request::METHOD_POST, '/libraries/'.$id.'/delete', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
        $crawler = $this->client->request(Request::METHOD_GET, '/libraries');
        self::assertCount(0, $crawler->filter('[data-library="'.$builtIn.'"] [data-library-delete]'), 'It has books');

        $this->client->submit($crawler->filter('[data-library="'.$id.'"] [data-library-make-default]')->form());
        self::assertTrue($this->library('Comics')->isDefaultLibrary());
        self::assertFalse($this->builtIn()->isDefaultLibrary());
        $crawler = $this->client->request(Request::METHOD_GET, '/libraries');
        self::assertCount(0, $crawler->filter('[data-library-delete]'));

        $this->client->submit($crawler->filter('[data-library="'.$builtIn.'"] [data-library-make-default]')->form());
        // A reader limited to it could see everything without it
        $this->user(UserFixture::CHILD_USERNAME)->setAllowedLibraries([$id]);
        $this->getEntityManager()->flush();
        $this->client->submit($this->client->request(Request::METHOD_GET, '/libraries')->filter('[data-library="'.$id.'"] [data-library-delete]')->form());
        self::assertSame('Comics', $this->library('Comics')->getName());

        $this->user(UserFixture::CHILD_USERNAME)->setAllowedLibraries([]);
        $this->getEntityManager()->flush();
        $this->client->submit($this->client->request(Request::METHOD_GET, '/libraries')->filter('[data-library="'.$id.'"] [data-library-delete]')->form());
        self::assertSame(1, $this->getService(LibraryRepository::class)->count([]));
        self::assertDirectoryExists($this->dir);
    }

    public function testAddsABookToALibraryAndMovesIt(): void
    {
        $this->submit(['name' => 'Comics', 'type' => 'local', 'path' => $this->dir]);
        $id = (int) $this->library('Comics')->getId();
        $consume = $this->getService(BookFileSystemManagerInterface::class)->getConsumeDirectory();
        (new Filesystem())->dumpFile($consume.'zz library controller.cbz', 'comic');

        $crawler = $this->client->request(Request::METHOD_GET, '/books/new/consume/files');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('button[name="consume"][value="'.$consume.'zz library controller.cbz"]')->form();
        $this->client->submit($form, ['library' => (string) $id]);
        self::assertResponseRedirects('/books/new/consume/files?library='.$id);
        self::assertFileDoesNotExist($consume.'zz library controller.cbz');
        $book = $this->getService(BookRepository::class)->findOneBy(['library' => $id]);
        self::assertInstanceOf(Book::class, $book);
        $file = $this->dir.'/'.$book->getFilePath();
        self::assertFileExists($file);

        $page = sprintf('/books/%d/%s', $book->getId(), $book->getSlug());
        $crawler = $this->client->request(Request::METHOD_GET, $page);
        $this->client->submit($crawler->filter('[data-book-move-library]')->form(), ['library' => (string) $this->builtIn()->getId()]);
        self::assertResponseRedirects($page);
        self::assertFileDoesNotExist($file);
        $moved = $this->getEntityManager()->find(Book::class, $book->getId());
        self::assertInstanceOf(Book::class, $moved);
        self::assertTrue($moved->getLibrary()?->isBuiltIn());
        self::assertTrue($this->getService(BookFileSystemManagerInterface::class)->fileExist($moved));

        $this->client->request(Request::METHOD_POST, sprintf('/books/library/%d/move', $book->getId()), ['_token' => 'forged', 'library' => $id]);
        self::assertResponseStatusCodeSame(403);
        $this->getService(BookFileSystemManagerInterface::class)->deleteBookFiles($moved);
    }

    public function testBrowsesTheFoldersOfTheServer(): void
    {
        (new Filesystem())->mkdir([$this->dir.'/b 10', $this->dir.'/B 2/inside', $this->dir.'/.hidden']);
        touch($this->dir.'/file');
        $folder = $this->browse(['type' => 'local'], $this->dir);
        self::assertSame(['path' => $this->dir, 'parent' => dirname($this->dir), 'usable' => true], array_diff_key($folder, ['folders' => 0]));
        self::assertSame([['name' => 'B 2', 'path' => $this->dir.'/B 2'], ['name' => 'b 10', 'path' => $this->dir.'/b 10']], $folder['folders']);
        self::assertSame($this->dir.'/B 2', $this->browse(['type' => 'local'], $this->dir.'/B 2/not there/../nor there')['path'], 'The closest folder');

        $root = $this->browse(['type' => 'local'], '');
        self::assertSame(['/', null, false], [$root['path'], $root['parent'], $root['usable']], 'The app is inside');
        self::assertIsArray($root['folders']);
        self::assertNotContains('/proc', array_column($root['folders'], 'path'));

        $this->client->request(Request::METHOD_POST, '/libraries/folders', ['_token' => 'forged', 'folder' => '/']);
        self::assertResponseStatusCodeSame(403);
        $this->client->loginUser($this->user(UserFixture::CHILD_USERNAME));
        $this->client->request(Request::METHOD_POST, '/libraries/folders', ['folder' => '/']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testBrowsesTheFoldersOfABucketBeforeSaving(): void
    {
        $this->s3->objects = ['novels/a.epub' => 'a', 'comics/x/1.cbz' => '1', 'comics/é & y/2.cbz' => '2', 'root.epub' => 'r'];
        $settings = ['name' => 'Bucket', 'type' => 's3', 'bucket' => FakeS3::BUCKET, 'endpoint' => FakeS3::ENDPOINT, 'accessKey' => 'access'];
        self::assertArrayHasKey('error', $this->browse($settings, '', 422), 'No secret key');

        $settings['plainSecretKey'] = 'secret';
        $root = $this->browse($settings, '');
        self::assertSame(['path' => '', 'parent' => null, 'usable' => true, 'folders' => [['name' => 'comics', 'path' => 'comics'], ['name' => 'novels', 'path' => 'novels']]], $root);
        $comics = $this->browse($settings, 'comics');
        self::assertSame(['', [['name' => 'x', 'path' => 'comics/x'], ['name' => 'é & y', 'path' => 'comics/é & y']]], [$comics['parent'], $comics['folders']]);
        self::assertSame('comics', $this->browse($settings, 'comics/x')['parent']);
        self::assertSame(1, $this->getService(LibraryRepository::class)->count([]), 'Nothing is saved');

        // Once saved, with the saved key
        $this->submit($settings + ['path' => 'comics']);
        $library = $this->library('Bucket');
        unset($settings['plainSecretKey']);
        self::assertSame($comics, $this->browse(['name' => 'Changed'] + $settings, 'comics', id: $library->getId()));
        $this->getEntityManager()->flush();
        $this->getEntityManager()->clear();
        self::assertSame('Bucket', $this->library('Bucket')->getName());
    }

    /**
     * @param array<string, string> $settings
     *
     * @return array<mixed>
     */
    private function browse(array $settings, string $folder, int $status = 200, ?int $id = null): array
    {
        $crawler = $this->client->request(Request::METHOD_GET, $id === null ? '/libraries/new' : '/libraries/'.$id.'/edit');
        $picker = $crawler->filter('[data-controller="library-folders"]');
        $this->client->request(Request::METHOD_POST, (string) $picker->attr('data-library-folders-url-value'), [
            '_token' => $picker->attr('data-library-folders-token-value'),
            'folder' => $folder,
            'library' => $settings,
        ]);
        self::assertResponseStatusCodeSame($status);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    public function testChoosesALibraryInTheSearch(): void
    {
        $builtIn = (string) $this->builtIn()->getId();
        $this->client->request(Request::METHOD_GET, '/all');
        self::assertSelectorNotExists('[data-live-field-param="library"]', 'No choice with one library');

        $this->submit(['name' => 'Zz Comics', 'type' => 'local', 'path' => $this->dir]);
        $comics = (string) $this->library('Zz Comics')->getId();
        $crawler = $this->client->request(Request::METHOD_GET, '/all');
        $choices = $crawler->filter('aside [data-live-field-param="library"]');
        self::assertCount(1, $choices, 'Only the libraries with results');
        self::assertStringContainsString('Books', $choices->text());
        self::assertStringContainsString('21', $choices->text());

        // One is chosen: the other one can be chosen too
        $crawler = $this->client->request(Request::METHOD_GET, '/all', ['filters' => ['library' => [$builtIn]]]);
        self::assertSame([$builtIn, $comics], $crawler->filter('aside [data-live-field-param="library"]')->extract(['data-live-value-param']));
        self::assertSelectorTextContains('[data-search-chip]', 'Books');

        // Also in the quick search
        $this->client->request(Request::METHOD_GET, '/search/palette', ['query' => 'odyssey', 'filters' => ['library' => [$comics]]]);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame(0, $data['found']);
        self::assertIsArray($data['facets']);
        self::assertContains(['field' => 'library', 'label' => 'Library', 'counts' => [
            ['value' => $builtIn, 'label' => 'Books', 'count' => 0, 'active' => false],
            ['value' => $comics, 'label' => 'Zz Comics', 'count' => 0, 'active' => true],
        ]], $data['facets']);

        // A reader of one library does not learn the name of the others
        $child = $this->user(UserFixture::CHILD_USERNAME)->setAllowedLibraries([(int) $builtIn]);
        $this->getEntityManager()->flush();
        $this->client->loginUser($child);
        $this->client->request(Request::METHOD_GET, '/all', ['filters' => ['library' => [$comics]]]);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Zz Comics', (string) $this->client->getResponse()->getContent());
        self::assertSelectorTextContains('#search-results-count', '0');
    }

    public function testLimitsAReaderToALibraryAndFiltersTheSearch(): void
    {
        $builtIn = (int) $this->builtIn()->getId();
        $child = $this->user(UserFixture::CHILD_USERNAME);
        $tags = $child->getAllowedTags();
        $crawler = $this->client->request(Request::METHOD_GET, '/user/'.$child->getId().'/edit');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="user"]')->form();
        $values = $form->getPhpValues();
        self::assertIsArray($values['user']);
        $values['user']['allowedLibraries'] = [(string) $builtIn];
        $this->client->request(Request::METHOD_POST, $form->getUri(), $values);
        self::assertResponseRedirects();
        self::assertSame([$builtIn], $this->user(UserFixture::CHILD_USERNAME)->getAllowedLibraries());
        self::assertSame($tags, $this->user(UserFixture::CHILD_USERNAME)->getAllowedTags());
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Books, '.$tags[0]);

        foreach ([$builtIn => 21, 999999 => 0] as $library => $count) {
            $this->client->request(Request::METHOD_GET, '/all', ['filters' => ['library' => [(string) $library]]]);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('#search-results-count', (string) $count);
        }
    }

    /**
     * @param array<string, string> $values
     */
    private function submit(array $values, string $url = '/libraries/new'): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        $fields = [];
        foreach ($values as $name => $value) {
            $fields['library['.$name.']'] = $value;
        }
        $this->client->submit($crawler->filter('form[name="library"]')->form(), $fields);
    }

    private function library(string $name): Library
    {
        $library = $this->getService(LibraryRepository::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Library::class, $library);

        return $library;
    }

    private function builtIn(): Library
    {
        $library = $this->getService(LibraryRepository::class)->findOneBy(['path' => '', 'type' => StorageType::Local]);
        self::assertInstanceOf(Library::class, $library);

        return $library;
    }

    private function user(string $username): User
    {
        $user = $this->getService(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }
}
