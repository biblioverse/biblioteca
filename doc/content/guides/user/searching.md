---
title: Searching for books
weight: 2
---

## The search palette

Press <kbd>Ctrl</kbd>+<kbd>K</kbd> (<kbd>⌘</kbd>+<kbd>K</kbd> on macOS) or <kbd>/</kbd>, or click the search bar at the
top of any page. Results appear as you type: titles, authors, series, tags and summaries are searched, and typos are
tolerated.

![The search palette](/images/screenshots/palette.webp)

- Matching **authors** and **series** come first, with their number of books and how many you read.
  <kbd>↵</kbd> opens their page, <kbd>Tab</kbd> (or the funnel button) filters the books by them instead.
- <kbd>↑</kbd> / <kbd>↓</kbd> select a result and show its details on the side, <kbd>↵</kbd> opens it.
- The chips under the search field narrow the search: a library, an author, a series, a genre, a place, an audience, your
  reading status… Active filters are shown next to the search field; remove one with its cross, or with <kbd>⌫</kbd> when the
  field is empty.
- <kbd>⇧</kbd>+<kbd>↵</kbd> (or "See all results") opens the full results page.
- The books you opened from the palette are listed when the search is empty.

Your search and filters are kept while you browse and when you reload the page, until you close the browser tab.

## The results page

The "All books" page shows the results as a grid with the filters on the side (behind the "Filters" button on small
screens), sorting, the number of books per page and bulk editing.

![The results page](/images/screenshots/search.webp)

- **Library**: only shown when you may see several libraries. Choose one or more of them.
- **Tags**: each kind of tag (genre, place, audience…) is its own filter, shown as a tree. Choosing a parent tag finds the
  books of its sub-tags too: *Adventure* also finds *Sea Adventure* and *Historical Adventure*. Tags of different kinds
  narrow the search (*Adventure* and *Paris*), tags of the same kind widen it (*Romance* or *Mystery*).
- **Authors** and **series**.
- **Unread / Read / Favorites**, next to the sort menu, filter on your own reading.
- **Needs attention** (librarians): books not verified yet, without tags or summary, using a parent tag instead of a
  sub-tag, missing a required kind of tag, with several tags of a kind that allows only one, or with tags not sorted yet.

Publisher and file format are not filters on the side, but the links on a book page (its publisher, for example) open
the results filtered on them.

When you type a query, results are sorted by **best match**: a match in the title or author ranks above a match in the
series or tags, which in turn ranks above a word found in the summary. Switch to another order with the sort menu.

If an embedding model is configured (see [Similar books](../../administrator/search-similar/)), the search is *hybrid*:
books that are about what you typed are found too, even without the exact words.

Books you have hidden are not shown, unless you enable "Show hidden books".

## Dynamic shelves

On the results page, open "Bulk actions on this page" and use "Save to a dynamic shelf": the shelf will always contain
the books matching the current search and filters. See [Shelves](../shelf/).
