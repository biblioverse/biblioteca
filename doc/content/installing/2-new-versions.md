---
title: Updating to new versions
weight: 3
---

{{< callout type="info" >}}
As a developer, you can use the script `./upgrade.sh` to update the application: `./upgrade.sh --all` also rebuilds the image and the assets, installs the dependencies, migrates the database and re-indexes the books. If you have local changes in the application code, they will be overwritten by the latest release.
{{< /callout >}}

{{% steps %}}

### Update the docker image

```bash
docker-compose pull
docker-compose up -d
```

### Update the database schema

```bash
docker compose exec biblioteca bin/console doctrine:migration:migrate --no-interaction
```

### Upgrade typesense (if needed)

When the `typesense/typesense` image version changes (for example from `29.1` to `30.2`), update it in your `docker-compose.yml` and recreate the container. The existing index in the `searchdata` volume is migrated automatically on startup, no reindex is required.

```bash
docker compose pull typesense
docker compose up -d typesense
```

{{< callout type="warning" >}}
Back up the `searchdata` volume before upgrading: typesense only supports downgrading to versions above `v27`.
{{< /callout >}}

### Update the typesense schema (if needed)

```bash
docker-compose exec biblioteca bin/console biblioverse:typesense:populate
```

### Clear the cache

```bash
docker-compose exec biblioteca bin/console cache:clear
```

{{% /steps %}}

## Before upgrading: backup and database version

- **Back up your database.** The migrations of this version delete the pending suggestions, the AI settings and the age
  categories (replaced by tags), and going back does not restore them.
- Check `serverVersion` in your `DATABASE_URL`: it must match your MariaDB. Former examples said `mariadb-10.3.39`; with a
  database created by a recent MariaDB, the migrations then stop with
  `TableEditor::setOptions(): Argument #1 ($options) must be of type array, null given`. For MariaDB 10.11 or later, use:

  ```env
  DATABASE_URL="mysql://db:db@db:3306/db?serverVersion=10.11.0-MariaDB&charset=utf8"
  ```

## Running from the source code: no more Node

The Docker image needs no change. If you run Biblioteca from a clone of the repository, the assets are no longer built
with npm: use `./upgrade.sh --with-assets` (formerly `--with-npm`), or the commands of
[Frontend assets](../../guides/developer/frontend/). You can delete `node_modules/` and `public/build/`.

## Libraries and S3 storage

This version adds [libraries](../../guides/administrator/libraries/): several folders or S3 buckets, each with its own
naming formats. After `doctrine:migrations:migrate`, your books are in a library named *Books* (`public/books`) and nothing
moves.

- Re-index once with `biblioverse:typesense:populate`: until then, the search does not offer the libraries, and users limited to
  some libraries find nothing in the search.
- Book files are now only sent by the application, which checks who may see them. The Docker image is configured for it.
  With **another web server than Apache**, refuse the files in `public/books` yourself, but not the pages under `/books/`.
  With nginx:

  ```nginx
  # Everything under /books/ goes to the application
  location ^~ /books/ { rewrite ^ /index.php last; }
  ```

## Tags, explorers and reader access

This version adds kinds and nesting to tags, the series, authors and tags explorers, and replaces the age categories
with allowed tags. After `doctrine:migrations:migrate`:

- Books with an age category get the matching **Audience** tag (*All Ages*, *10+*, *13+*, *16+*, *Adults*), and users
  limited to an age category get these tags as **allowed tags**. See [Users and access](../../guides/administrator/adding-users/).
- Re-index once, so that the search knows the tags' parents and kinds:

  ```bash
  docker compose exec biblioteca bin/console biblioverse:typesense:populate
  ```

  Until then, the search falls back to exact tags, and limited users only find the books with one of their allowed tags.
- Then sort your tags into kinds and trees on Librarian → [Tags](../../guides/administrator/tags/), or let an AI client
  do it with the `organize_tags` prompt.

## Upgrading Typesense to v30

Biblioteca now targets Typesense `30.2`. Change the image in your `docker-compose.yml`:

```yaml
  typesense:
    image: typesense/typesense:30.2
```

Typesense reuses its existing data directory, so documents don't need to be re-imported for the upgrade itself.
However, this version of Biblioteca changes the books index (embedding fields, new filters) and adds the authors and
series indexes, so re-index once after upgrading:

```bash
docker compose up -d typesense
docker compose exec biblioteca bin/console biblioverse:typesense:populate
```

## AI features replaced by MCP

Biblioteca no longer calls AI models itself: the AI model settings, the "generate" buttons, the assistant chat and the
`books:ai*` and `books:*-harmonize` commands are removed. Connect an AI client through [MCP](../../guides/administrator/mcp/)
instead: it updates summaries, tags, authors and series directly. The Suggestions page is removed too; the database
migration deletes the pending suggestions and the stored AI settings.
