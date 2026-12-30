---
weight: 11
title: Running commands
---

Multiple helper commands are available to help you manage your library. 
For simplicity, only the command is listed here, you will need to prefix it depending on your installation:


With a standard docker compose environment: `docker-compose exec php bin/console <command>`

## `app:create-admin-user`
Create an admin user. This commande takes the username and the password as parameters. You should need this command only
during the first installation, as you can create users from the interface.

## `books:check`
Check the integrity of all books.

## `books:extract-cover`                    
Tries to extract the cover from all books that do not have one and saves it in the `public/covers` folder.

## `books:relocate`
Lists the books whose file is not where the naming formats put it; with `--force`, moves them. Needed only if you want
Biblioteca to manage your folders (see also the Relocation page in the [cleanup tools](../library-cleanup/)).

## `books:cleanup`
Finds the books whose file is missing; with `--delete`, removes them from the library.
The books of a folder that is not mounted, or of a bucket that does not answer, are left alone.

## `books:scan`                              
Will scan the folders and buckets of all the [libraries](../libraries/) and add all books to the database. If a book already
exists, it will be updated. `--library="Comics"` scans one library.

Without `--library`, the books of the consume folder are added too, to the default library. `--consume` only adds these, and `--library` then
tells where to put them. `--book-path=<file>` adds one file.

## `books:move`
Moves the books of a [library](../libraries/) to another one: `books:move "Books" "Comics" --extension=cbz`. Only shows them
unless you add `--force`. `--extension` and `--serie` limit it to some formats or series, and can be repeated.

## `cache:clear`
Clears the cache

## `doctrine:migrations:migrate`
Executes all missing database migrations.

## `app:backup-db`
Creates a sql backup of the database in the `backups folder`.

## `biblioverse:typesense:populate`
Re-creates the search indexes (books, authors, series) and re-imports the library. Run it after upgrading, or after
changing the embedding model.
