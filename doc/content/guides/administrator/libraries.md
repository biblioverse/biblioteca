---
title: Libraries and S3 storage
weight: 9
---

A library is a place where books are stored, with its own way of naming files. Biblioteca starts with one, **Books**: the
`public/books` folder. Add others from **Administration → Libraries** (`/libraries`), for example to keep comics on
another disk or novels in an S3 bucket. Readers see one catalogue. With several libraries, the search and the
quick search (Ctrl+K) let them choose one or more **libraries**.

## A folder of the server

Choose the folder with **Browse**, or type its absolute path. Biblioteca only sees the folders **of the container**, so
mount yours first:

```yaml
    volumes:
      - <books_folder>:/var/www/html/public/books
      - /mnt/disk2/comics:/libraries/comics
```

The folder may also be inside another library, like `/var/www/html/public/books/comics`. The next scan of the new library
takes over the books that were already added from there; their metadata and the reading progress stay.

## An S3 bucket

Any S3 compatible storage: Amazon S3, MinIO, Garage, Cloudflare R2, Backblaze B2…

- **Server address**: empty for Amazon S3, otherwise the address of your server, like `https://s3.example.com`.
- **Bucket in the path of the address**: most self-hosted servers need it.
- **Folder**: only use this folder of the bucket. Empty for the whole bucket. **Browse** lists its folders once the bucket
  and the keys are filled in.
- **Access key** and **secret key**: they need to list, read, write and delete the objects of the bucket. The secret key is
  encrypted with your `APP_SECRET` before it is saved, and never shown again.

Biblioteca checks that it can use the bucket before saving.

{{< callout type="warning" >}}
Set your own `APP_SECRET` first, and keep it. With the example value, a copy of your database is enough to read the key.
If `APP_SECRET` changes, enter the secret keys again.
{{< /callout >}}

Reading, downloading or converting a book needs its file on the server: it is downloaded the first time, into
`var/library/`. The files used least recently are removed over `LIBRARY_CACHE_MAX_MB` (5 GB by default). Covers are always
stored on the server.

## Naming formats

Each library can have its own folder and file name formats, and others for the **books in a series**. Empty formats use
the ones of the `.env` file. See [the placeholders](../filesystem/). For example, for comics:

| Setting | Format | Result |
| --- | --- | --- |
| Folder of the books in a series | `{serie-raw}` | `Blacksad/` |
| File name of the books in a series | `{serieIndex}-{title}` | `3-red-soul.cbz` |

After a change of format, move the books on the Relocation page or with `books:relocate`.

## Files managed by another tool

Uncheck **Biblioteca manages the files** when another tool (Calibre, a sync script…) owns the folder: Biblioteca then adds
the books where they are, and never moves, renames or adds files there. Deleting a book still deletes its file.

## Adding and moving books

- `books:scan` adds the new files of every library, `books:scan --library="Comics"` those of one.
- Files in the consume folder go to the library you choose on the **Add books** page, the default one unless you change it.
- Move a book from its page (**Paths**), or many at once:

  ```bash
  bin/console books:move "Books" "Comics" --extension=cbz --extension=cbr          # dry run
  bin/console books:move "Books" "Comics" --extension=cbz --extension=cbr --force  # move the files
  ```

The original file is deleted last, once the copy is complete.

If a folder is not mounted or a bucket does not answer, its books are not treated as missing: `books:cleanup --delete`
leaves them alone.

## Limiting a user to some libraries

See [Users and access](../adding-users/).
