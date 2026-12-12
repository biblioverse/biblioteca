---
title: Updating to new versions
weight: 3
---

{{< callout type="info" >}}
As a developer, you can use the script `./update.sh` to update the application. If you have local changes in the application code, they will be overwritten by the latest release. 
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

### Update the typesense schema (if needed)

```bash
docker-compose exec biblioteca bin/console biblioverse:typesense:populate
```

### Clear the cache

```bash
docker-compose exec biblioteca bin/console cache:clear
```

{{% /steps %}}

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
