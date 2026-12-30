---
weight: 8
title: MCP (AI clients)
---

Biblioteca has no AI model of its own. Instead, it is an [MCP](https://modelcontextprotocol.io) server: connect the AI
client you already use (Claude, ChatGPT, an IDE…) and it can search your library, read what is known about each book,
and update summaries, tags, authors and series. A client sees what you see: readers limited to some tags only get their
books, authors, series and tags. As on the web, only administrators can change books. Changes are applied right away, as if you made them
yourself; the tools ask the client to leave verified books alone unless you tell it otherwise.

## Connecting a client

1. On your profile page, open the **MCP** tab and create a token. Copy it: it is shown only once. Each token acts as
   you; revoke it from the same page.
2. Add the server to your client. The endpoint is `https://<your instance>/mcp` (Streamable HTTP), with the header
   `Authorization: Bearer <token>`. For example, with Claude Code:

   ```bash
   claude mcp add --transport http biblioteca https://library.example.com/mcp --header "Authorization: Bearer <token>"
   ```

The MCP endpoint must be reachable by the client: for a client running outside your network, the instance needs to be
exposed over HTTPS.

## Tools

| Tool | |
|---|---|
| `search_books` | Search by text (titles, authors, series, tags, summaries) and filter by author, series, tag or reading status |
| `get_book` | Metadata, the [library](../libraries/) of the book and where its file is in it (`library` and `path`, also in every list of books: the folders often name the series), problems of the current summary, the language to write in, and what the **book file** says: the publisher description, subjects, ISBN and the opening text. Clients that can search the web are told to use it (with the ISBN) when the file says too little |
| `list_books_needing_work` | Books with a missing or problematic summary, without tags, whose tags break the rules of their kinds (`tag_issues`), or not verified yet (`not_verified`) |
| `set_verified` | Mark books as verified once their metadata is checked, or as not verified again; up to 100 at once (administrators) |
| `list_tags` | The tags of the library, most used first, with their kind and parent tag; filter on a kind (`none`: the tags to sort) |
| `list_tag_kinds` | The kinds of tags (genre, place, audience…) and their rules |
| `create_tag_kind` | Add a kind of tags with its rules (required, single, sub-tags only); a re-index is then asked for on the tags page (administrators) |
| `organize_tags` | Give tags a kind and nest them under a parent tag (administrators) |
| `update_summary` | Replace the summary. Refused, with the reason, when it is empty, not in the expected language, or reads like a refusal (administrators) |
| `update_tags` | Replace the tags; the library's spelling of existing tags is kept, the title, series and authors are never tags, and what still breaks the rules of the kinds is returned (administrators) |
| `update_metadata` | Correct the title (typos), the authors, the series or the language of a book (administrators) |
| `merge_tags` | Replace some tags with another one on every book: synonyms, translations, typos, renames (administrators) |
| `remove_tags` | Remove tags from every book (administrators) |
| `list_authors` | The authors of the library, sorted by name, with their number of books |
| `list_series` | The series of the library, sorted by name, with their number of books |
| `merge_series` | Replace the spellings of a series with one on every book (administrators) |
| `list_missing_books` | The books to find, volumes of series and standalone books: those already recorded, and the numbers missing in each series that nobody identified yet (administrators) |
| `add_missing_books` | Record books that the library does not have, volumes of a series or standalone books, with their title, authors, ISBN…; see [Missing books](../library-cleanup/#missing-books). Up to 100 at once (administrators) |
| `remove_missing_books` | Remove recorded books that do not exist or that you do not want (administrators) |
| `merge_authors` | Replace the spellings of an author with one on every book ("Tolkien", "J R R Tolkien" → "J.R.R. Tolkien"; administrators) |

The client also gets ready-made prompts: `write_summaries`, `tag_books` (following the [kinds of tags](../tags/)), `organize_tags` (sort the existing tags into kinds and trees), `harmonize_tags`, `harmonize_authors`, `harmonize_series` and `find_missing_books` (compare your series with the published volumes and record those you lack). The `harmonize_*` prompts have the client propose its merges as a table, with the book counts of a dry run, and wait for your go before applying them.

`merge_tags`, `remove_tags`, `merge_authors`, `merge_series` and `organize_tags` change the whole library at once and cannot be undone. Each one has a `dryRun` option that lists the books it would change, and every change is
logged (who, what, which books).

Merging authors or series does not move the book files: run `bin/console books:relocate` afterwards if your folder naming
uses `{author}` or `{serie}`.

## Settings

`SUMMARY_LANGUAGE` (environment variable): the language summaries and tags must be written in, e.g. `fr`. Empty: the
language of each book.
