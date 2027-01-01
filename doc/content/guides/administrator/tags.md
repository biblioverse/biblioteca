---
title: Organizing tags
weight: 4
---

Books keep their tags as plain words, so nothing changes for Kobo, OPDS or your files. On top of them, Librarian →
**Tags** lets you give each tag a **kind** and nest tags under others.

![The tags page of the librarian](/images/screenshots/librarian-tags.webp)

## Kinds

A kind groups tags of the same nature. Three are created for you, and you can rename, add or delete them under
**Kinds** on the overview:

| Kind | Rules |
|---|---|
| **Genre** | *Required*: every book should have one. *Sub-tags only*: books get the most precise genre |
| **Place** | none: a book can be in *Europe* as well as in *Paris* |
| **Audience** | *Single*: a book should have at most one. *Sub-tags only* |

- **Required**: every book should have a tag of this kind.
- **Single**: a book should have at most one tag of this kind.
- **Sub-tags only**: a tag with sub-tags is only for searching; books should get one of its sub-tags (*Urban Fantasy*
  rather than *Fantasy*).

Each kind becomes its own filter in the search and its own tree on the [Tags page](../../user/exploring/#tags). The
overview shows how many books have a tag of each kind.

{{< callout type="info" >}}
Changing the rules of a kind asks for an update of the search index: a button appears at the top
of the page and does it in the background, by batches.
{{< /callout >}}

## Nesting

Put precise tags under a broader one: *Urban Fantasy* and *High Fantasy* under *Fantasy*, *London* and *Paris* under
*Europe*. A nested tag takes the kind of its parent.

- Searching a parent finds the books of all its sub-tags.
- A tag with sub-tags is a **parent**. In a kind of *sub-tags only*, books should get one of its sub-tags instead:
  books still using such a parent are listed in the [books to check](../library-cleanup/#books-to-check), and flagged on the book page and in the edit
  dialog, and the overview lists those parents.
- The tag autocomplete on books only suggests the tags books should get, with their path and kind.

## Working with tags

Click a tag in the tree to open it:

![A tag](/images/screenshots/librarian-tag.webp)

- See its path, how many books use it directly and with its sub-tags, and a few of its books.
- Add a **sub-tag**, even one no book uses yet: create the tree first, then tag the books.
- Change its **kind** and **parent**.
- **Rename or merge**: changes the tag on every book. Give the name of another tag to merge both; the kept tag keeps
  its kind and sub-tags.
- **Forget**: removes the tag from the tree (its sub-tags move up); books keep the tag.
- **Delete**: removes the tag from every book and from the tree, after a confirmation. Also on each row of
  **To sort**, to get rid of tags you don't want.

**To sort** lists the tags without a kind, the most used first: choose a kind or a parent for many tags at once, then
save.

![The tags to sort](/images/screenshots/librarian-sort.webp)

## With an AI client

The [MCP](../mcp/) tools `list_tag_kinds`, `create_tag_kind` and `organize_tags`, and the `organize_tags` prompt, let an
AI client sort your existing tags for you: it proposes a kind and a parent for each tag. The `tag_books` prompt tags books following
the kinds and their rules.
