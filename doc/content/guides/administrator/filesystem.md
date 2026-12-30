---
weight: 10
title: Filesystem and relocation
---

You can manage the file structure of your book by hand and run a command to have them in biblioteca, or you can ask biblioteca
to relocate them to a path format of your choice.

## Available placeholders
```
{author} => Author, lowercase, slugified,
{author-uc} => Author, first letters capitalized,
{author-raw} => Author raw,
{authorFirst} => First letter of author's name,
{title} => Title, lowercase, slugified,
{title-uc} => Title, first letters capitalized
{title-raw} => Title raw
{serie} => serie, lowercase, slugified
{serie-uc} => Serie, first letters capitalized
{serie-raw} => Serie raw
{serieIndex} => Index in serie
{language} => Language of the book,
{extension} => Book extension,
```

The folder format is set with `BOOK_FOLDER_NAMING_FORMAT` (for example `{authorFirst}/{author}/{serie}/{title}`) and the
file name with `BOOK_FILE_NAMING_FORMAT` (for example `{serie}-{serieIndex}-{title}`), see [the .env configuration]({{< relref "/installing/dotenv-config.md" >}}).
Each [library](../libraries/) can have other formats, also for the books in a series only.

## Allowing relocation: `ALLOW_BOOK_RELOCATION`

`ALLOW_BOOK_RELOCATION` decides whether biblioteca is allowed to move and rename your book files. It is enabled by default.
The current value is shown on the instance configuration page (admin only).

### When enabled (`ALLOW_BOOK_RELOCATION=1`, default)

- Books added to the `consume` folder are moved to the path built from the formats above when they are imported.
- Admins get a "Relocate" action on the book page, and a "relocate all" action on the "not verified" page, to move
  books whose path no longer matches the format (for example after editing the author or the series).
- The `books:relocate` command moves every book that is not at its calculated path. It only shows what it would do
  unless you add `--force`:
  ```bash
  bin/console books:relocate          # dry run
  bin/console books:relocate --force  # move the files
  ```

Only admins can relocate books from the interface. Covers are moved together with the book.

### When disabled (`ALLOW_BOOK_RELOCATION=0`)

Biblioteca never touches your folder structure:

- imported books stay where you put them, including in the `consume` folder (except if you import them into another
  [library](../libraries/): they are moved to it);
- books cannot be moved from a library to another;
- the relocation buttons are hidden and the relocation URLs are denied;
- `books:relocate` refuses to run.

Use this if another tool (Calibre, a sync script, a read-only mount…) owns the files. The path format settings are
then only used for the books imported into another library. To protect one folder only, uncheck "Biblioteca manages the files" in its [library](../libraries/) instead.

{{< callout type="warning" >}}
Relocating renames files on disk. Make a backup before running `books:relocate --force` on a large library, and
check the dry run output first.
{{< /callout >}}
