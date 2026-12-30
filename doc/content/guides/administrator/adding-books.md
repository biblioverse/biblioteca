---
weight: 1
title: Adding books
---

{{< callout type="warning" >}}
A few users have been using Biblioteca for a while now without any major issue. However, as with
any tool, there might be bugs or issues. If you find any, please report them and always make backups of your data
and files.
{{< /callout >}}

Supported formats: **EPUB**, **MOBI**, **PDF** and comics (**CBZ**, **CBR**, **CB7**, **CBT**). Each book has one file.
Covers and metadata (title, authors, series, summary…) are read from the files when they are added.

## Uploading from the browser
**Add books** (the upload button next to the search) lets administrators upload files from their computer; the page shows
the size limits of your server (raise `PHP_UPLOAD_MAX_FILESIZE` and `PHP_POST_MAX_SIZE` for large comics).


## Add books from command
Any book in the `public/books` folder will be added to the database when you run the `books:scan` command. If a book 
already exists, its location in the filesystem will be updated, but metadata will not be overwritten.

You can periodically run this command to automatically add new books. It scans every [library](../libraries/), or one with
`--library="Comics"`.

## Adding books from a folder
Adding books to the `public/books/consume` will list them in the `/books/new/consume/files` page.
This is useful when you want to add books to the library but don't want to add them to the database yet or to mount a 
folder where books might arrive later (Maybe like a download folder 🫢). With several [libraries](../libraries/), choose
where each book goes.


## Verified status
When books are added to the database, their "verified" status is set to false and a link to all unverified books is 
available in the menu.

{{< card link="/biblioteca/guides/administrator/verified" title="More about verified status" >}}
