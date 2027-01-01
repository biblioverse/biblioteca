<?php

namespace App\Tests;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Repository\BookRepository;
use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserInterface;

class SmokeTest extends WebTestCase
{
    public function testBookPage(): void
    {
        $client = static::createClient();
        $bookRepository = static::getContainer()->get(BookRepository::class);

        self::assertInstanceOf(BookRepository::class, $bookRepository);

        $book = $bookRepository->findOneBy(['title' => 'Moby Dick']);

        self::assertInstanceOf(Book::class, $book);

        $userRepository = static::getContainer()->get(UserRepository::class);

        self::assertInstanceOf(UserRepository::class, $userRepository);

        $testUser = $userRepository->findOneBy(['username' => UserFixture::USER_USERNAME]);
        $childUser = $userRepository->findOneBy(['username' => UserFixture::CHILD_USERNAME]);

        self::assertInstanceOf(UserInterface::class, $testUser);
        self::assertInstanceOf(UserInterface::class, $childUser);

        $client->loginUser($testUser);

        $client->request(Request::METHOD_GET, '/books/'.$book->getId().'/'.$book->getSlug());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', $book->getTitle());

        $client->request(Request::METHOD_GET, '/books/'.$book->getId().'/aaaaaaaaaa');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', $book->getTitle());

        $client->request(Request::METHOD_GET, '/books/'.$book->getId().'/'.$book->getSlug().'/read');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-controller="ebook-reader"][data-ebook-reader-file-value$="/file"]');
        // Scripts in the books must not run, those of the page must
        self::assertMatchesRegularExpression("/^script-src 'nonce-([^' ]+)' 'strict-dynamic'; object-src 'none'; base-uri 'self'$/", (string) $client->getResponse()->headers->get('Content-Security-Policy'));
        preg_match("/'nonce-([^']+)'/", (string) $client->getResponse()->headers->get('Content-Security-Policy'), $nonce);
        self::assertSame([$nonce[1] ?? ''], array_values(array_unique($client->getCrawler()->filter('script:not([src])')->extract(['nonce']))));

        $client->loginUser($childUser);

        $client->request(Request::METHOD_GET, '/books/'.$book->getId().'/'.$book->getSlug());
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Aloha');
    }

    public function testUrls(): void
    {
        $client = static::createClient();
        $userRepository = static::getContainer()->get(UserRepository::class);

        self::assertInstanceOf(UserRepository::class, $userRepository);

        $testUser = $userRepository->findOneBy(['username' => 'admin@example.com']);

        self::assertInstanceOf(UserInterface::class, $testUser);

        $client->loginUser($testUser);

        foreach ($this->getUrlList() as $url => $params) {
            $client->request(Request::METHOD_GET, $url);
            if (array_key_exists('redirect', $params) && $params['redirect'] === true) {
                $client->followRedirect();
            }
            self::assertResponseIsSuccessful($url);
            // The page body must be rendered as HTML, not escaped as text by the layout
            if (str_starts_with((string) $client->getResponse()->headers->get('Content-Type'), 'text/html')) {
                self::assertGreaterThan(0, $client->getCrawler()->filter('#js-main > *')->count(), $url.': empty or escaped page body');
            }
        }
    }

    private function getUrlList(): array
    {
        return [
            '/' => [],
            '/reading-list' => [],
            '/all' => [],
            '/user/' => [],
            '/user/1/edit' => [],
            '/user/kobo/' => [],
            '/user/kobo/1/edit' => [],
            '/user/kobo/logs' => [],
            '/user/profile' => [],
            '/user/profile?tab=opds' => [],
            '/user/profile?tab=kobo' => [],
            '/shelves/crud/' => [],
            '/shelves/crud/1/edit' => [],
            '/shelf/test-shelf' => [],
            '/configuration' => [],
            '/books/new/consume/files' => [],
            '/books/new/consume/upload' => [],
            '/groups/serie' => [],
            '/groups/serie?view=all' => [],
            '/groups/authors' => [],
            '/groups/authors?view=all&sort=progress' => [],
            '/groups/author' => [],
            '/groups/author/h' => [],
            '/groups/tags' => [],
            '/groups/tags?view=other' => [],
            '/groups/tags?kind=1' => [],
            '/groups/publisher' => [],
            '/books/1/the-odyssey' => [],
            '/librarian/books' => [],
            '/librarian/books?view=tags_unsorted&sort=author' => [],
            '/librarian/books?view=all&sort=serie&q=dracula' => [],
            '/librarian/authors' => [],
            '/librarian/series' => [],
            '/librarian/missing-books' => [],
            '/librarian/tags' => [],
            '/librarian/tags?view=unsorted' => [],
            '/librarian/tags?kind=1' => [],
            '/librarian/relocation' => [],
            '/librarian/series/edit?name=test' => [],
            '/timeline' => [],
            '/timeline?type=book' => [],
            '/timeline?year=2023' => [],
            '/timeline/book/2023' => ['redirect' => true],
            '/autocomplete/group/serie' => [],
            '/autocomplete/group/authors' => [],
            '/autocomplete/group/tags' => [],
            '/autocomplete/group/publisher' => [],
            '/autocomplete/group/serie?query=a' => [],
            '/autocomplete/group/authors?query=a' => [],
            '/autocomplete/group/tags?query=a' => [],
            '/autocomplete/group/publisher?query=a' => [],
            '/authors/Charles Dickens' => [],
            '/authors/Charles%20Dickens' => [],
            '/series/test' => [],
        ];
    }
}
