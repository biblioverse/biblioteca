---
title: Cleaning up the library
weight: 5
---

Metadata gets messy as a library grows: the same author written three ways, a series with a missing volume, books
without summary. The **Librarian** menu gathers the tools to fix it.

## Books to verify

New books are *not verified*. **To verify** lists them, with bulk editing of their authors, series and tags; check a
book's metadata, fix it, then mark it as verified. See [Verified books](../verified/).

![The books to verify](/images/screenshots/not-verified.webp)

## Needs attention

In the search filters, **Needs attention** finds the books that are not verified, have no tags or no summary, or whose
tags break the rules of their [kinds](../tags/). Combine it with other filters, then edit the books in bulk.

## Authors

**Authors cleanup** finds the names that are probably the same person: same name with different case, accents,
punctuation, initials or order ("Verne, Jules" and "Jules Verne"), and close spellings (typos, transliterations).

![Authors written in several ways](/images/screenshots/authors-cleanup.webp)

Choose the spelling to keep and merge: every book gets it, and Biblioteca remembers the other spellings, so books added
later are corrected too. *Not the same person* hides a suggestion for good. Names that are probably not an author
("Unknown", a file name, several authors in one) are listed too.

## Series

**Series cleanup** lists the series written in several ways, and the series to check: missing or doubled volume numbers,
books without a number, titles that are only a volume number ("T05").

![Series to check](/images/screenshots/series-cleanup.webp)

**Edit the volumes** opens the series editor: renumber the volumes, fix their titles and authors on one page.

Admins also see these problems on the [Series and Authors pages](../../user/exploring/) ("Volumes to check",
"Similar names").

## Files in the wrong place

When Biblioteca manages your folders (see [Filesystem](../filesystem/)), **Relocation** lists the books whose file is
not where the naming format puts it, for example after merging authors, and moves them. Books whose file is missing are
listed too. Moving files must be enabled with `ALLOW_BOOK_RELOCATION=1` (the default). The
books of a library [managed by another tool](../libraries/#files-managed-by-another-tool) are never moved.

## With an AI client

An AI client connected through [MCP](../mcp/) can do most of this for you: write the missing summaries, tag books,
merge the spellings of authors, series and tags. The library-wide changes are reserved to administrators, and the
`harmonize_*` prompts ask for your approval first.
