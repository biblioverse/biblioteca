# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Overview

Biblioteca is a Symfony 8 web application for managing large ebook libraries. It runs inside Docker (MariaDB + Typesense + Apache/PHP 8.5). Nearly all local commands are meant to be run inside the `biblioteca` container — the `justfile` wraps `docker compose run` so that e.g. `just phpunit` executes `composer run test-phpunit` inside the container.

## Commands

All commands below are run through `just` (which `docker compose run`s inside the `biblioteca` service) unless noted.

- `just install` — `composer install`
- `just lint` — runs rector (dry), php-cs-fixer (dry), phpstan
- `just phpcs` — apply php-cs-fixer (NOT dry-run; `just test-phpcs` is dry-run)
- `just rector` — apply rector (NOT dry-run; `composer test-rector` is dry-run)
- `just phpstan` — PHPStan level 9 on `src/` and `tests/`
- `just phpunit` — full PHPUnit run with `XDEBUG_MODE=coverage`. Pass args after `--`, e.g. `just phpunit tests/SampleTest.php` or `just phpunit --filter=SomeTest`
- `just phpunit-xdebug` — PHPUnit with an xdebug debug session (`XDEBUG_TRIGGER=1`)
- `just tests` — runs the full `composer test` pipeline (phpcs, phpstan, rector, phpunit, phpunit-coverage-clover)
- `just console <cmd>` — `bin/console <cmd>` (e.g. `just console doctrine:migrations:migrate`)
- `just console-xdebug <cmd>` — same, with xdebug trigger set
- `just tailwind [--watch]` — `bin/console tailwind:build`: rebuilds the stylesheet, needed after changing classes or CSS (the other assets need no build in dev, there is no Node)

### Test setup

`phpunit.xml.dist` defines three testsuites: `Project Test Suite` (default, excludes Kobo and SmokeTest), `kobo` (everything under `tests/Controller/Kobo` and `tests/Kobo`), and `smoketest` (`tests/SmokeTest.php`). Use `--testsuite=<name>` to target one.

Before running tests the database must be initialized via `composer test-init` (drops+creates test DB, runs migrations, loads fixtures, populates Typesense). The CI workflow in `.github/workflows/tests.yml` is the authoritative reference for a clean test bootstrap.

## Architecture

### Request boundaries / firewalls

Three distinct authentication contexts (plus the token-based `mcp` firewall, see below) are wired in `config/packages/security.yaml`:

- `main` — session/form login for the web UI (`App\Entity\User`, `username` property).
- `kobo` — stateless, path `^/kobo`, uses `App\Security\KoboAccessTokenAuthenticator` + `KoboTokenHandler`. Kobo devices authenticate via an access token extracted from the URL.
- `opds` — stateless, path `^/opds/`, Symfony `access_token` with `OpdsTokenHandler` + `OpdsTokenExtractor`.

When adding endpoints, place them under the right prefix: Kobo controllers live in `src/Controller/Kobo/` and OPDS in `src/Controller/OPDS/`. Never assume a session in Kobo/OPDS code paths.

### Kobo integration

The `src/Kobo/` tree is a fairly self-contained subsystem: `Proxy/` relays requests to the real Kobo cloud (toggled by `KOBO_PROXY_ENABLED` / `KOBO_PROXY_USE_EVERYWHERE` env vars), `Request/`/`Response/`/`Serializer/` model the Kobo API contracts, `SyncToken/` and `UpstreamSyncMerger` handle sync state, `Kepubify/` wraps the external `kepubify` binary (path from `KEPUBIFY_BIN`), and `ImageProcessor/` handles cover transforms. `KoboProxyListener` is registered as a high-priority kernel.request listener — it can short-circuit the normal router for proxied Kobo endpoints.

### MCP server (AI integration)

There is no built-in LLM client anymore: the app exposes an MCP server (`symfony/mcp-bundle`, config in `config/packages/mcp.yaml`, endpoint `/mcp`) and external AI clients do the work. Tools live in `src/Mcp/Tool/` (search, get book, update metadata/summary/tags, merge authors/series/tags…), prompts in `src/Mcp/Prompt/`. The `mcp` firewall authenticates `/mcp` with a bearer token (`McpTokenHandler`); users manage tokens from the web UI (`McpTokenController`). `src/Metadata/` holds helpers used to judge/clean metadata (language detection, summary quality).

### Filesystem and book layout

`App\Service\BookFileSystemManagerInterface` (impl: `BookFileSystemManager`) owns the on-disk layout — path templates come from `BOOK_FOLDER_NAMING_FORMAT` and `BOOK_FILE_NAMING_FORMAT` env vars (placeholders like `{author}`, `{serie}`, `{title}`). In the `test` env this is aliased to `App\Tests\FileSystemManagerForTests`, which points at `tests/Resources/` — tests that touch book files go through this, never the real public dir. Any code that reads/writes book files should depend on the interface, not the concrete class. Covers are extracted by `App\Service\BookFiles\BookImageExtractor` over `ComicArchive` (ZIP read by PHP, RAR through `unrar`, 7z through 7-Zip, one entry at a time). The comic/PDF reader gets its pages from `/books/{id}/pages/{n}`: `BookFiles\ReaderPages` lists the pages (cached) and extracts each one on first request into `var/reader/` (shared by users, pruned at `READER_CACHE_MAX_MB`); `tests/Service/BookFileSystemManagerTest.php` exercises the layout on a temporary directory with generated EPUB/CBZ/PDF files.

### Libraries

A `Library` (`src/Entity/Library.php`, admin pages `/libraries`) is a folder or an S3 bucket with its own naming formats (also for books in a series only); `Book.library` null = the default library. The one with an empty path is built-in: `public/books` (`app.books_directory`) with its `consume/` folder. `src/Library/`:

- `Storage/LibraryStorage` (`LocalStorage`, `S3Storage` over `async-aws/s3`: never send an ACL) works on paths relative to the library. `StorageException` means the storage cannot be used, never "no such file": check `BookFileSystemManagerInterface::preloadLibraries()` before treating books as missing.
- `Libraries` gives the library, storage and location of a book; libraries can be nested (`nested()`, `pathsInParents()`).
- A remote book needs a local copy to be read: `BookFileSystemManagerInterface::getBookFile()` downloads it into `var/library/` (`RemoteFileCache`, `LIBRARY_CACHE_MAX_MB`). It is slow: use `getBookSize()`, `fileExist()` or `isOnThisServer()` when the file itself is not needed.
- S3 secret keys are entered in the UI, encrypted by `SecretCipher` (key from `APP_SECRET`), never sent back to the browser.
- `LibraryMover` moves books between libraries (copy, save, then delete the original). `Library::isRelocation()` false: another tool owns the files, `RelocationVoter` denies.
- Covers are always local (`covers/library-<id>/` for the libraries that are not built-in).
- The search offers the libraries as a facet when the reader may see several (`SearchHelper::addLibraryGroup()`); names only come from `Libraries::visibleTo()`.
- Book files are only sent by controllers (`BookFileResponse`, after `BookVoter`): `public/.htaccess` refuses direct requests.

Tests: `App\Tests\TemporaryLibraryTrait` (services on a temporary directory) and `App\Tests\Library\FakeS3` (bucket in memory). Never run `books:relocate --force` in the test env: it renames the fixtures in `tests/Resources/books`.

### Authors, series, titles

- Authors are strings on `Book`. Merges (cleanup page `/librarian/authors`, MCP `merge_authors`, renames on the groups page) record `AuthorAlias` rows; `BookAuthorAliasListener` replaces those spellings on every book saved. Name matching (`Metadata/Authors/AuthorNames`) ignores case, accents, punctuation, initials and name order.
- Series: `Metadata/Series/SeriesHealth` (missing/duplicate numbers, unnumbered books, volume-only titles); librarian pages `/librarian/series` and `/librarian/series/edit?name=`. Books with a null or 0 index are "unnumbered" and come after the volumes.
- Missing books: `MissingBook` is a book to find, a volume (series + number, unique) or a standalone book (both null), recorded by the MCP tools `add_missing_books` / `list_missing_books` / `remove_missing_books` (prompt `find_missing_books`), never a `Book`. `MissingBookRepository::findOpen()` leaves out those whose number a book of the series has (nothing is deleted when the book is added), `Metadata/StandaloneMissingBooks::findOpen()` the standalone ones the library has (same title and an author in common); `SeriesHealth` counts them as missing (`unidentified`: the gaps nobody recorded); series merges move them. Shown to admins only, on the series page (volumes) and `/librarian/missing-books` (`Metadata/MissingBookList`: a tab for the series, folded, and one for the standalone books by author; search, sorts, pages), with search links to the user's Prowlarr/Jackett (`IndexerLinks`, addresses set on the configuration page or `PROWLARR_URL`/`JACKETT_URL`; the server never calls them).
- Explorers `/groups/serie` and `/groups/authors` (`GroupController::explore()`): `Metadata/Groups/BookGroups` reads, once per request, the series and authors of the books the reader may see (books, covers, tags with parents, progress, dates); `GroupExplorer` builds the overview sections (continue, to start, recent, favourite genres), the filtered and sorted list (status, tag, letter, text), the rail (tag trees counted in series/authors) and, for admins, badges from `SeriesHealth` / `AuthorDuplicateFinder`. The old `/groups/{type}/{letter}` pages redirect there (publishers keep theirs). The search palette only suggests the authors and series a limited reader may see.
- `Book::getDisplayTitle()` shows "Series #5" for titles that are only a volume number ("T05"): use it wherever a title is shown (web, Kobo, OPDS); it is indexed as `display_title`.
- Read book files through `BookFiles\SafeEbook`, never `Kiwilan\Ebook\Ebook` directly: php-ebook deletes empty files it opens. PDF files go through `BookFiles\PdfDocument` (Ghostscript: page count, metadata, rendering), never php-ebook nor Imagick: they load the whole file in memory or render every page, and get CMYK colors wrong. `Metadata\FileMetadataComparison` compares a book with its file's metadata (EPUB, ComicInfo.xml).

### Tags

Books keep their tags as strings (`Book::normalizeTag()` spelling). The `tag` table (`Tag`, compared without case) gives a tag a kind (`TagKind`: required = every book needs one, single = at most one, leafOnly = books should get sub-tags, not a parent: `TagCatalog::mustUseSubtag()`) and a parent tag. `Metadata/Tags/TagCatalog` reads all of it once per request (paths, issues, marks); `TagEditor` changes it and re-indexes the affected books (merges and renames go through `TagEditor::merged()`). The search index has `tag_paths` (tags + parents: the tags filter uses it, so a parent finds its sub-tags) and `tag_marks` (parent/missing/several/unsorted, for the counts of the home page and the "attention" filter of `SearchCriteria`, which the search no longer offers but old links and shelves use), computed through the catalog that `BookTagCatalogListener` gives `Book` statically. `TagUsage` counts the books per tag (directly and with sub-tags) and per kind (`forReader()`: only the books the reader's age category allows, and what they read); `TagExplorer` builds the trees and tiles of the two explorers: `/groups/tags` for readers (`GroupController::tags()`, read-only, tags without books hidden, reading progress) and `/librarian/tags`: tree of the kinds and tags on the side, and an overview, a kind, a tag (sub-tags, kind/parent, rename/merge, books) or the tags to sort in the panel. Index updates only send `tag_paths`/`tag_marks` (a whole document would compute its embedding again), batched once per save (`TagEditor::deferred()`). Changing the required/single rules needs a re-index of every book (button on `/librarian/tags`; `TagEditor::markReindexNeeded()` asks for it, `TagEditor::createKind()` too when the new kind has a rule). In search, tags of different kinds are AND-ed and each kind is its own facet. MCP: `list_tags`, `list_tag_kinds`, `create_tag_kind`, `organize_tags`, `list_books_needing_work` (`tag_issues`), prompts `tag_books` and `organize_tags`.

### Books to check (librarians)

`/librarian/books` (`LibrarianBookController`, menu "Books to check", `/not-verified` redirects there) is where books are worked on in bulk; the search page is for readers and has no librarian action. `Metadata/BookWorklist` reads light rows of every book in one pass from the database (not the search index): it counts each view (`VIEWS`: the "attention" values, then `all`), filters (text, author, series, tag with sub-tags, folder, library) and sorts, which also group the page. Only the books of the page are hydrated, their edition dialog is loaded on demand. `worklist_controller.js` sends the actions (verify, tags, authors, series, publisher, covers, relocation) to `/librarian/books/apply` by batches, for the selected books or every id of the view (`/librarian/books/ids`); `selection_controller.js` (checkboxes per item, group, page, Shift+click) is shared with the missing books page.

### Reader access

There are no age categories: a user may be limited to some libraries (`User::getAllowedLibraries()`, `library_id` in the index) and to some tags (`User::getAllowedTags()`, e.g. Audience tags): they only see the books with one of them or one of their sub-tags, and, with `allowedWithoutKind`, the books without any tag of that kind. `Security/BookAccess` applies it everywhere: `filterBy()` in every search (`SearchHelper::prepareQuery()`, similar books; uses the indexed `tag_paths` and `tag_kinds`), `restrict()` on the database queries (`BookRepository`, Kobo sync, `TagUsage`), `allows()` in `BookVoter`, static shelves), `catalogTags()` for the tag names offered besides those of the books (they tell about hidden books). Editing books is for admins only (`BookVoter::EDIT`), in every Live Component action that writes and in MCP (`ReadableBooks::editable()`). The fixtures' child user allows "All Ages" and books without an Audience tag, so Moby Dick (tagged "Adults") is hidden from them; tests deleting tags keep `TagFixture::NAME_KEYS`.

### Search

Typesense is the search backend, integrated via `biblioverse/typesense-bundle`. Index population: `bin/console biblioverse:typesense:populate`. Books are indexed on save by `BookBulkIndexer` (the bundle's `IndexCollectionSubscriber` is switched off at each flush; indexing is off in tests): the embedding is computed from `embedding_source` (tags + summary, `Book::getEmbeddingSource()`), a slow call to the embedding model, so a book whose tags and summary did not change is sent with action `update` and without `embedding_source`, and Typesense keeps its embedding. Changes on many books (merges, bulk edits, series editor) go through `BookBulkIndexer::deferred()`: the saved books are imported by batches of 100 at the end. While an admin paused the embeddings (`EmbeddingPause`, instance configuration page, banner in `ui/_search_index_warning.html.twig` until the next populate), no book is sent with its `embedding_source`. Wrapper services live in `src/Service/Search/`. Embedding config is controlled by `TYPESENSE_EMBED_*` env vars.

### Doctrine

- Entities in `src/Entity/` (auto-mapped), migrations in `migrations/`.
- Gedmo extensions (Tree, Timestampable, Sluggable) are registered as doctrine event listeners in `config/services.yaml`; `Timestampable` uses `Psr\Clock\ClockInterface` which is overridden to `App\Tests\TestClock` in tests so time can be mocked.
- Custom DQL functions registered: `JSON_CONTAINS`, `MONTH`, `YEAR`.
- PHPStan type alias for reading state: `ReadingStateCriteria` (see `phpstan.neon`).

### Async work

`config/packages/messenger.yaml` uses a Doctrine transport for the `async` queue. Mailer messages are routed async by default. A long-running worker is needed in prod to process these.

### Frontend

- Tailwind v4 + the Symfony UX Toolkit **shadcn kit** (no Bootstrap). Kit components are copied into `templates/components/` (`Button`, `Card`, `Dialog`, `DropdownMenu`, `Sidebar`, …; add more with `bin/console ux:install <name> --kit=shadcn`) and used as `<twig:Button variant="outline">`. App components (Live Components such as `BookSearch`, `BookEdit`, `InlineEditInteraction`) live next to them.
- Layouts: `templates/ui/bare.html.twig` (no shell: login, errors, reader) and `templates/ui/base.html.twig` (inset sidebar + header, modelled on the shadcn `dashboard-01` block; blocks `title`, `actions`, `body`). Inside component tags `{% block %}` and `_self` macros do not work: capture blocks beforehand and use includes instead of macros. Shared partials are under `templates/ui/` (book card/grid/row, section heading, form card).
- Styles: `assets/styles/ui.css` only (design tokens = shadcn variables, terracotta primary, dark mode via the `.dark` class set from the user's theme or the system). The TailwindBundle compiles it with the standalone Tailwind binary (version in `config/packages/symfonycasts_tailwind.yaml`) into `var/tailwind/`; it only finds classes in the files of the `@source` lines. Tom Select (autocomplete) and the search palette (`search-palette-controller.js` renders BEM markup) are restyled there.
- Forms use `templates/form/ui_layout.html.twig`, set globally in `config/packages/twig.yaml`.
- Icons: Lucide through UX Icons (`<twig:ux:icon name="lucide:…">`), stored in `assets/icons/` so production never fetches them: run `bin/console ux:icons:lock` after adding icons (dynamic names, e.g. the menu icons mapped by the `|lucide` filter, need `ux:icons:import`).
- No Node nor bundler: AssetMapper serves `assets/` as is, so relative JS imports need their `.js` extension. Packages are in `importmap.php` (`bin/console importmap:require`, downloaded to `assets/vendor/`, not committed). `assets/foliate-js/` is a trimmed copy of foliate-js (EPUB and MOBI rendering), which is not on npm: its README tells what was changed and how to update it. In production, `tailwind:build --minify` then `asset-map:compile` write `public/assets/` and `var/assets/`: delete both if they exist in dev, they hide later changes.
- Entries: `ui` (every page), `login` (cover wall). The ebook reader is a lazy Stimulus controller (`ebook_reader_controller.js`), so other pages do not load foliate-js. Its page has a Content-Security-Policy with a nonce (`BookController::read()`, `cspNonce` in `ui/bare.html.twig`) that stops the scripts in the books from running as the user: inline scripts added there need the nonce, inline event handlers do not work. `importmap()` can be called only once per page: override the `importmap` block with `importmap(['ui', 'my-entry'])`. Stylesheets imported in `assets/ui.js` load in the order of the imports (Tom Select before `ui.css`, which restyles it). Stimulus controllers are in `assets/controllers/` (`confirm_controller.js` asks before a Live action: `data-action="confirm#ask live#action"`).
- Live actions: prevent the default with the Stimulus option (`data-action="live#action:prevent"`), `prevent|` is no longer a Live modifier. Components changing other parts of the page dispatch `manager:flush` (reloads the page, see `assets/ui.js`); otherwise they re-render only themselves. A component with a form bound to an entity it also changes must `resetForm()` after the change, or the form puts the former values back on render.
- In lists of books, get the reader's interaction with `book_interaction(book)` (one query for the page, `BookInteractionLookup`), not `book.lastInteraction(app.user)` (one query per book).
- Tests hook on `id`/`data-*` attributes (e.g. `data-book-card`, `#search-results-count`), not on styling classes.

### Errors

Users must be able to report errors: the error page (`templates/bundles/TwigBundle/Exception/error.html.twig`) shows the message, also of server errors, and a reference (`ErrorHandling/ErrorReference`, also added to the log records of the request as `error_reference`) with a "copy the details" button. XHR requests waiting for JSON get `{error, reference}`. Controllers that `fetch()` use `assets/error-report.js` (`responseError()`, `showError()`: a toast that stays) instead of failing silently.

### Home page

`DefaultController::index()` renders `default/dashboard.html.twig` from `Service/Home/HomeFeed` (one query loads the reader's interactions, `states()`): the hero (book being read last, else the first "up next"), the other books being read, "up next" (next unread volume of the series the reader is in — a series waits while its next volume is being read —, then the reading list oldest first, then the latest books added with the tags the reader reads, weighted by rarity, one per series) and "because you read" (`SimilarBooks` on the last finished book; without results the page falls back to books of two random tags). Admins get `Service/Home/LibraryHealth`: the "needs attention" counts read from the search index facets, linking to the views of `/librarian/books`. Stats and the activity chart come last.

### Caches

`BookRepository::getAll{Authors,Series,Tags,Publishers}()` (counts over every book, per reader) are cached in the `book_groups.cache` pool (`EventListener/BookGroupsCache`, array adapter in tests): flushes changing a book's authors, series, tags or publisher clear them all, interaction and allowed tags changes clear the reader's, tag and kind changes clear them all (they decide which books a limited reader sees). Writes that bypass Doctrine's unit of work (DQL `update`/`delete`) must call `BookGroupsCache::clear()`.

### Config values

`App\Config\ConfigValue` reads `InstanceConfiguration` (DB-stored settings) with env-var fallback. Many parameters in `config/services.yaml` follow the `env(FOO)` default pattern — check there before adding new env vars.

## Conventions

- PHP ≥ 8.5, PHPStan level 9 — expect strict types and fully-typed iterables (the only relaxed rules are `missingType.generics` and the generic `no value type specified in iterable type array` warning).
- Code style: `@Symfony` preset via php-cs-fixer (`.php-cs-fixer.dist.php`) — run `just phpcs` before committing non-trivial changes. Rector is also enforced (`rector.php`).
- New services are autowired/autoconfigured from `src/`; `src/Entity/`, `src/DependencyInjection/`, and `Kernel.php` are excluded.
- Tests that need a deterministic clock should use `App\Tests\TestClock` (public in test env).
- Documentation site is a separate Hugo + Hextra project under `doc/` (Hugo Modules, no `package.json`); build locally with `hugo server` in `doc/`. Full user docs live at https://biblioverse.github.io/biblioteca/.
