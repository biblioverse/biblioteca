---
title: Reporting an error
weight: 1
---

When something goes wrong, Biblioteca shows what happened instead of a blank page:

- The error page shows the **message** of the error and an **error reference**, a short code like `0AEDA835`.
- Errors in the background (search, saving your reading progress, the librarian tools) appear in a red message at the
  bottom of the screen, with the same reference. It stays until you close it.

**Copy the error details** copies the message, the address, the time and the reference: send them to your
administrator, or paste them in a [GitHub issue](https://github.com/biblioverse/biblioteca/issues).

## For administrators

The reference is written in the logs with the error (`error_reference` in the log line), so you can find what happened:

```bash
docker compose logs biblioteca | grep 0AEDA835
```

{{< callout type="info" >}}
The stack trace is only shown when `APP_DEBUG` is enabled. Don't enable it on an instance open to the internet.
{{< /callout >}}
