<?php

namespace App\Menu;

use App\Entity\Shelf;
use App\Entity\User;
use App\Service\Search\SearchCriteria;
use Knp\Menu\FactoryInterface;
use Knp\Menu\ItemInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

final class MenuBuilder
{
    /**
     * @var array<string|mixed>
     */
    private array $defaultAttr = [
        'attributes' => ['class' => 'MenuItem'],
        'linkAttributes' => ['class' => 'MenuLink'],
    ];

    /**
     * Add any other dependency you need...
     */
    public function __construct(private readonly FactoryInterface $factory, private readonly Security $security, private readonly RequestStack $requestStack)
    {
    }

    public function isBookRoute(): bool
    {
        $currentRequest = $this->requestStack->getCurrentRequest();

        return $currentRequest?->attributes->get('_route') === 'app_book';
    }

    public function isSerieRoute(): bool
    {
        $currentRequest = $this->requestStack->getCurrentRequest();

        return $currentRequest?->attributes->get('_route') === 'app_serie_detail';
    }

    public function isAuthorRoute(): bool
    {
        $currentRequest = $this->requestStack->getCurrentRequest();

        return $currentRequest?->attributes->get('_route') === 'app_author_detail';
    }

    public function getRouteParams(array $params): array
    {
        $currentRequest = $this->requestStack->getCurrentRequest();

        $extractedParams = [];
        foreach ($params as $param) {
            $extractedParams[$param] = $currentRequest?->attributes->get($param);
        }

        return $extractedParams;
    }

    public function createMainMenu(): ItemInterface
    {
        $menu = $this->factory->createItem('root');
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return $menu;
        }

        $this->addLibrary($menu, $user);
        $this->addMyReading($menu, $user);

        if ($this->security->isGranted('ROLE_ADMIN')) {
            $librarian = $menu->addChild('librarian_divider', ['label' => 'menu.librarian'])
                ->setExtra('header', true)
                ->setExtra('icon', 'pencil-square');
            $librarian->addChild('menu.addbooks', ['route' => 'app_book_consume', ...$this->defaultAttr])->setExtra('icon', 'cloud-arrow-up-fill');
            $librarian->addChild('menu.librarian-books', ['route' => 'app_librarian_books', ...$this->defaultAttr])->setExtra('icon', 'patch-question-fill');
            $librarian->addChild('menu.author-cleanup', ['route' => 'app_author_cleanup', ...$this->defaultAttr])->setExtra('icon', 'person-gear');
            $series = $librarian->addChild('menu.series-cleanup', ['route' => 'app_series_cleanup', ...$this->defaultAttr])->setExtra('icon', 'collection-gear');
            $series->addChild('series-editor', ['route' => 'app_series_editor'])->setDisplay(false);
            $librarian->addChild('menu.missing-books', ['route' => 'app_missing_books', ...$this->defaultAttr])->setExtra('icon', 'book-missing');
            $librarian->addChild('menu.tag-cleanup', ['route' => 'app_tags', ...$this->defaultAttr])->setExtra('icon', 'tags-fill');
            $librarian->addChild('menu.relocation', ['route' => 'app_relocation', ...$this->defaultAttr])->setExtra('icon', 'folder-sync');

            $admin = $menu->addChild('admin_divider', ['label' => 'menu.admin'])
                ->setExtra('header', true)
                ->setExtra('icon', 'gear-fill');
            $admin->addChild('menu.libraries', ['route' => 'app_libraries', ...$this->defaultAttr])->setExtra('icon', 'hdd-stack');
            $admin->addChild('menu.useradmin', ['route' => 'app_user_index', ...$this->defaultAttr])->setExtra('icon', 'people-fill');
            $admin->addChild('menu.kobodevices', ['route' => 'app_kobodevice_user_index', ...$this->defaultAttr])->setExtra('icon', 'tablet');
            $admin->addChild('menu.instanceconfig', ['route' => 'app_instance_configuration_index', ...$this->defaultAttr])->setExtra('icon', 'sliders');
        }

        return $menu;
    }

    /**
     * The current user's account: a button pinned to the bottom of the sidebar, opening these entries.
     */
    public function createUserMenu(): ItemInterface
    {
        $user = $this->security->getUser();
        $menu = $this->factory->createItem('root', ['label' => $user instanceof User ? $user->getUsername() : '']);
        if (!$user instanceof User) {
            return $menu;
        }

        foreach ([
            'profile' => ['profile.my-profile', 'person-fill'],
            'kobo' => ['kobo.device.reader-settings', 'tablet'],
            'ereader' => ['ereader_email.title', 'envelope-fill'],
            'opds' => ['opds.access-settings', 'rss-fill'],
            'mcp' => ['mcp.title', 'plug-fill'],
        ] as $tab => [$label, $icon]) {
            $menu->addChild('profile_'.$tab, [
                'label' => $label,
                'route' => 'app_user_profile',
                'routeParameters' => $tab === 'profile' ? [] : ['tab' => $tab],
            ])->setExtra('icon', $icon);
        }
        $menu->addChild('menu.logout', ['route' => 'app_logout'])->setExtra('icon', 'box-arrow-right')->setExtra('divider', true);

        return $menu;
    }

    private function addLibrary(ItemInterface $menu, User $user): void
    {
        $books = $menu->addChild('books_divider', ['label' => 'menu.books'])
            ->setExtra('header', true)
            ->setExtra('icon', 'book-half');

        $books->addChild('menu.home', ['route' => 'app_dashboard', ...$this->defaultAttr])->setExtra('icon', 'house-fill');
        if ($user->isDisplayAllBooks()) {
            $allBooks = $books->addChild('menu.allbooks', ['route' => 'app_allbooks', ...$this->defaultAttr])->setExtra('icon', 'book-fill');

            if ($this->isBookRoute()) {
                $params = $this->getRouteParams(['slug', 'book']);
                $allBooks->addChild('book', ['route' => 'app_book', 'routeParameters' => $params])->setDisplay(false);
            }
        }
        if ($user->isDisplaySeries()) {
            $series = $books->addChild('menu.series', ['route' => 'app_groups', 'routeParameters' => ['type' => 'serie'], ...$this->defaultAttr])->setExtra('icon', 'collection-fill');

            if ($this->isSerieRoute()) {
                $params = $this->getRouteParams(['name']);
                $series->addChild('serie', ['route' => 'app_serie_detail', 'routeParameters' => $params])->setDisplay(false);
            }
        }
        if ($user->isDisplayAuthors()) {
            $author = $books->addChild('menu.authors', ['route' => 'app_groups', 'routeParameters' => ['type' => 'authors'], ...$this->defaultAttr])->setExtra('icon', 'feather');

            if ($this->isAuthorRoute()) {
                $params = $this->getRouteParams(['name']);
                $author->addChild('serie', ['route' => 'app_author_detail', 'routeParameters' => $params])->setDisplay(false);
            }
        }
        if ($user->isDisplayTags()) {
            $books->addChild('menu.tags', ['route' => 'app_groups', 'routeParameters' => ['type' => 'tags'], ...$this->defaultAttr])->setExtra('icon', 'tags-fill');
        }
        if ($user->isDisplayPublishers()) {
            $books->addChild('menu.publishers', ['route' => 'app_groups', 'routeParameters' => ['type' => 'publisher'], ...$this->defaultAttr])->setExtra('icon', 'building');
        }
    }

    private function addMyReading(ItemInterface $menu, User $user): void
    {
        $reading = $menu->addChild('reading_divider', ['label' => 'menu.myreading'])
            ->setExtra('header', true)
            ->setExtra('icon', 'bookmark-heart-fill')
            // Managing shelves is an action on the section, not one more shelf
            ->setExtra('action', ['route' => 'app_shelf_crud_index', 'icon' => 'pencil', 'label' => 'menu.editshelves']);

        $reading->addChild('menu.readinglist', ['route' => 'app_readinglist', ...$this->defaultAttr])->setExtra('icon', 'list-task');
        if ($user->isDisplayTimeline()) {
            $reading->addChild('menu.timeline', ['route' => 'app_timeline', ...$this->defaultAttr])->setExtra('icon', 'calendar2-week');
        }

        foreach ($user->getShelves() as $shelf) {
            /** @var Shelf $shelf */
            if ($shelf->isDynamic()) {
                // Open the search page when the shelf's filter can be shown as facets, the shelf page otherwise
                $filters = SearchCriteria::filtersFromFilterQuery($shelf->getQueryFilter() ?? '', $user->getId());
                $link = $filters === null
                    ? ['route' => 'app_shelf', 'routeParameters' => ['slug' => $shelf->getSlug()]]
                    : ['route' => 'app_allbooks', 'routeParameters' => (new SearchCriteria($shelf->getQueryString() ?? '', $filters, $shelf->getQueryOrder() ?? ''))->toUrlParameters()];
                $reading->addChild($shelf->getSlug(), ['label' => $shelf->getName(), ...$link, ...$this->defaultAttr])
                    ->setExtra('icon', 'funnel-fill')->setExtra('translation_domain', false);
            } else {
                $reading->addChild($shelf->getSlug(), ['label' => $shelf->getName(), 'route' => 'app_shelf', 'routeParameters' => ['slug' => $shelf->getSlug()], ...$this->defaultAttr])
                    ->setExtra('icon', 'bookshelf')->setExtra('translation_domain', false);
            }
        }
        if ($user->getShelves()->count() === 0) {
            $reading->addChild('menu.editshelves', ['route' => 'app_shelf_crud_index', ...$this->defaultAttr])->setExtra('icon', 'plus-lg');
        }
    }
}
