<?php

declare(strict_types=1);

namespace App\Tests\Component;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Twig\Components\InlineEditInteraction;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The reading panel of the book page shows the new state right after a change, without reloading the page.
 */
class InlineEditInteractionTest extends KernelTestCase
{
    use InteractsWithLiveComponents;

    private User $user;
    private Book $book;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $this->user = $user;
        $book = $this->em()->getRepository(Book::class)->findOneBy([], ['id' => 'ASC']);
        self::assertInstanceOf(Book::class, $book);
        $this->book = $book;
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        foreach ($em->getRepository(BookInteraction::class)->findBy(['book' => $this->book->getId(), 'user' => $this->user->getId()]) as $interaction) {
            $em->remove($interaction);
        }
        $em->flush();
        parent::tearDown();
    }

    public function testThePanelShowsTheNewState(): void
    {
        $panel = $this->panel();

        foreach (['rs-started', 'rs-finished', 'rs-not-started'] as $status) {
            $panel->call('toggleReadStatus', ['value' => $status]);
            self::assertSame([$status], $this->pressed($panel, 'read-status'), $status);
        }

        foreach (['rl-to-read', 'rl-ignored', 'rl-undefined'] as $list) {
            $panel->call('toggleReadingList', ['value' => $list]);
            self::assertSame([$list], $this->pressed($panel, 'reading-list'), $list);
        }

        $panel->call('changeRating', ['value' => 4]);
        self::assertStringContainsString('title="4/5" aria-pressed="true"', $panel->render()->toString());
        self::assertStringContainsString('title="5/5" aria-pressed="false"', $panel->render()->toString());
    }

    public function testOnlyListsReloadThePage(): void
    {
        $panel = $this->panel()->call('toggleReadStatus', ['value' => 'rs-started']);
        self::assertStringNotContainsString('manager:flush', (string) $panel->response()->getContent());

        $menu = $this->createLiveComponent(InlineEditInteraction::class, ['book' => $this->book])->actingAs($this->user);
        $menu->call('toggleReadStatus', ['value' => 'rs-finished']);
        self::assertStringContainsString('manager:flush', (string) $menu->response()->getContent());
    }

    private function panel(): TestLiveComponent
    {
        // The component is mounted outside a request: it needs the user too
        $tokenStorage = static::getContainer()->get('security.token_storage');
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);
        $tokenStorage->setToken(new UsernamePasswordToken($this->user, 'main', $this->user->getRoles()));

        return $this->createLiveComponent(InlineEditInteraction::class, ['book' => $this->book, 'layout' => 'panel'])->actingAs($this->user);
    }

    /**
     * @return list<string>
     */
    private function pressed(TestLiveComponent $panel, string $attribute): array
    {
        preg_match_all('/aria-pressed="true" data-'.$attribute.'="([a-z-]+)"/', $panel->render()->toString(), $matches);

        return $matches[1];
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
