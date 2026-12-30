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

## Missing books

**Missing books** is your list of books to find, the volumes completing your series and standalone books: title, authors,
publisher, year, ISBN and notes. An AI client fills it through [MCP](../mcp/): give it the prompt `find_missing_books`, or ask "which volumes of
Discworld am I missing?". It can also record the volumes published after the last one you have, which Biblioteca cannot
guess from the numbers. For a book that is not in a series, ask "add Piranesi by Susanna Clarke to my missing books".

Administrators see the volumes at their place on the page of the series, marked **To find**. They are not books: they
are not in the search, the statistics, OPDS nor on the Kobo. A volume leaves the list by itself once a book with the same
series and number is in the library, a standalone book once a book with the same title and author is; they come back if
that book is deleted. Remove the ones you do not want from the
list.

If you use [Prowlarr](https://prowlarr.com) or [Jackett](https://github.com/Jackett/Jackett), give their addresses on the
[configuration page](../instance-configuration/) (or with `PROWLARR_URL` and `JACKETT_URL`): each missing book then has
links opening a search there, by title and author, or by series and number. Your browser opens these links, so give the
address you use yourself, not the name of a Docker container. To search in some categories only, give the address of the
whole search with `{query}`, for example `http://192.168.1.10:9696/search?query={query}&categories=7000`.

## Files in the wrong place

When Biblioteca manages your folders (see [Filesystem](../filesystem/)), **Relocation** lists the books whose file is
not where the naming format puts it, for example after merging authors, and moves them. Books whose file is missing are
listed too. Moving files must be enabled with `ALLOW_BOOK_RELOCATION=1` (the default). The
books of a library [managed by another tool](../libraries/#files-managed-by-another-tool) are never moved.

## With an AI client

An AI client connected through [MCP](../mcp/) can do most of this for you: write the missing summaries, tag books,
merge the spellings of authors, series and tags. The library-wide changes are reserved to administrators, and the
`harmonize_*` prompts ask for your approval first.
