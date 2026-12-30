---
title: Users and access
weight: 2
---

## First user
You create the first administrator when installing Biblioteca (see the `app:create-admin-user`
[command](../commands/)). You need administrator rights to add other users.

## Adding users
Administrators manage the users from **Administration → Users** (`/user`): add users, change their roles, set or change
their password.

![The users](/images/screenshots/users.webp)

Each user has their own reading progress, reading list, shelves, Kobo devices, OPDS access and settings.

## Roles
- **User**: reads books, changes their own settings, creates their own shelves and syncs their devices.
- **Administrator**: everything a user can do, plus managing users and the library (adding, editing and deleting books,
  the librarian pages, the library-wide [AI tools](../mcp/)).

## Limiting a user to some books

To give a child (or anyone) access to only part of the library, give them **allowed tags** on their user page: they only
see the books with one of these tags or one of their sub-tags, everywhere: home page, search, series and authors,
Kobo sync, OPDS, AI clients, downloads.

![A user limited to some tags](/images/screenshots/user-edit.webp)

Audience tags are made for this: tag your books *All Ages*, *Young Readers* or *Adults* (see
[Organizing tags](../tags/)), then allow *All Ages* and *Young Readers* to a child. Allowing a parent tag allows all its
sub-tags.

**Also the books without a tag of kind** lets the user see the books that have no tag of that kind yet, for example the
books whose audience is not set. Leave it empty to be strict: new books stay hidden from the user until they get one of
their allowed tags.

Leave the allowed tags empty to give access to every book.

With several [libraries](../libraries/), you can also check the **allowed libraries** of a user: they only see the books of
these libraries. With allowed tags too, a book must match both. Check none to give access to every library.

{{< callout type="info" >}}
Before, users had a maximum *age category*. Upgrading converts it: books get the matching Audience tag (*All Ages*,
*10+*, *13+*, *16+*, *Adults*) and limited users get the tags up to their former limit, plus the books without an
Audience tag, as before.
{{< /callout >}}
