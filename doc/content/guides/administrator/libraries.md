---
title: Libraries and S3 storage
weight: 9
---

A library is a place where books are stored, with its own way of naming files. Biblioteca starts with one, **Books**: the
`public/books` folder. Add others from **Administration → Libraries** (`/libraries`), for example to keep comics on
another disk or novels in an S3 bucket. Readers see one catalogue. With several libraries, the search and the
quick search (Ctrl+K) let them choose one or more **libraries**.

![The libraries](/images/screenshots/libraries.webp)

New books go to the **default** library unless you choose another. **Make default** changes it.

## A folder of the server

Choose the folder with **Browse**, or type its absolute path. Biblioteca only sees the folders **of the container**, so
mount yours first:

```yaml
    volumes:
      - <books_folder>:/var/www/html/public/books
      - /mnt/disk2/comics:/libraries/comics
```

![Choosing the folder of a library](/images/screenshots/library-folders.webp)

The web server of the container (`www-data`) must be able to read the folder, and to write in it unless
[another tool manages the files](#files-managed-by-another-tool). Biblioteca checks it before saving.

Then add the books that are already there: `bin/console books:scan --library="Comics"`.

The folder may also be inside another library, like `/var/www/html/public/books/comics`. The next scan of the new library
takes over the books that were already added from there; their metadata and the reading progress stay.

## An S3 bucket

Any S3 compatible storage: Amazon S3, MinIO, Garage, Cloudflare R2, Backblaze B2…

- **Server address**: empty for Amazon S3, otherwise the address of your server, like `https://s3.example.com`.
- **Bucket in the path of the address**: most self-hosted servers need it.
- **Region**: needed for Amazon S3 outside `us-east-1`; other servers tell which one they expect.
- **Folder**: only use this folder of the bucket. Empty for the whole bucket. **Browse** lists its folders once the bucket
  and the keys are filled in.
- **Access key** and **secret key**: they need to list, read, write and delete the objects of the bucket. The secret key is
  encrypted with your `APP_SECRET` before it is saved, and never shown again.

Biblioteca checks that it can use the bucket before saving. On Amazon S3, this policy is enough:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {"Effect": "Allow", "Action": "s3:ListBucket", "Resource": "arn:aws:s3:::my-books"},
    {"Effect": "Allow", "Action": ["s3:GetObject", "s3:PutObject", "s3:DeleteObject"], "Resource": "arn:aws:s3:::my-books/*"}
  ]
}
```

Keep the bucket private: Biblioteca sends the books itself, after checking who may read them.

{{< callout type="warning" >}}
Set your own `APP_SECRET` first, and keep it. With the example value, a copy of your database is enough to read the key.
If `APP_SECRET` changes, enter the secret keys again.
{{< /callout >}}

Reading, downloading or converting a book needs its file on the server: it is downloaded the first time, into
`var/library/`. The files used least recently are removed over `LIBRARY_CACHE_MAX_MB` (5 GB by default). This folder can be
lost or emptied at any time. Covers are always stored on the server.

The first scan of a bucket downloads **every book** to read its metadata: it takes time, and some providers charge for the
traffic. The next scans only download the files that are new or whose size changed.

## Naming formats

Each library can have its own folder and file name formats, and others for the **books in a series**. Empty formats use
the ones of the `.env` file. See [the placeholders](../filesystem/). For example, for comics:

| Setting | Format | Result |
| --- | --- | --- |
| Folder of the books in a series | `{serie-raw}` | `Blacksad/` |
| File name of the books in a series | `{serieIndex}-{title}` | `3-red-soul.cbz` |

After a change of format, move the books on the Relocation page or with `books:relocate`.

Changing the **folder or the bucket** of a library does not move its files: move them yourself, or create another library
and [move the books](#adding-and-moving-books) to it.

## Files managed by another tool

Uncheck **Biblioteca manages the files** when another tool (Calibre, a sync script…) owns the folder: Biblioteca then adds
the books where they are, and never moves, renames or adds files there. Deleting a book still deletes its file. The
default library must be managed by Biblioteca, except `public/books`.

`ALLOW_BOOK_RELOCATION=0` stops Biblioteca from moving or renaming the books of any library, see [Filesystem and relocation](../filesystem/).

## Adding and moving books

- `books:scan` adds the new files of every library, `books:scan --library="Comics"` those of one.
- Files in the consume folder go to the library you choose on the **Add books** page, the default one unless you change it.
  From the command line: `books:scan --consume --library="Comics"`.
- Move a book from its page (**Paths**), or many at once, all the books of a library or only some formats or series
  (`--extension`, `--serie`):

  ```bash
  bin/console books:move "Books" "Comics" --extension=cbz --extension=cbr          # dry run
  bin/console books:move "Books" "Comics" --extension=cbz --extension=cbr --force  # move the files
  ```

The original file is deleted last, once the copy is complete.

The same file is only added once: a copy of a book that is already in another library is reported as already added.

If a folder is not mounted or a bucket does not answer, its books are not treated as missing: `books:cleanup --delete`
leaves them alone.

## Removing a library

A library can be removed once it has no books and no user is limited to it. Only its settings go: its folder or its bucket
is left as it is. The default library cannot be removed, choose another default first.

## Backups

`app:backup-db` saves the database only. Also save:

- the folders and the buckets of your libraries;
- `public/covers`;
- your `APP_SECRET`: without it, the secret keys of the buckets have to be entered again.

## Limiting a user to some libraries

See [Users and access](../adding-users/).
