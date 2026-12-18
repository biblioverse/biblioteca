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
