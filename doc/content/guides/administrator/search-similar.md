---
weight: 9
title: Similar Books
---

You can provide typesense with an embedding model that will allow it to suggest similar books based on your tags and on the book description.

To do so, add the following line to your .env:
```
TYPESENSE_EMBED_MODEL='ts/e5-small'
```

This will use typesense's integrated models to generate the embeddings and the vector search.
The embedding is computed from the tags and summary of each book, so similar books are about the same things rather
than by the same author (books with neither tags nor summary get no suggestions). It is also used to make the main
search *hybrid* (keyword + semantic).

Semantic matches are only included when they are close enough to the query. You can tune this with
`TYPESENSE_EMBED_DISTANCE_THRESHOLD` (cosine distance, default `0.6`; lower is stricter):

```
TYPESENSE_EMBED_DISTANCE_THRESHOLD=0.5
```

After changing the embedding model, re-index your books with `bin/console biblioverse:typesense:populate`.

You can use your own ollama or online provider as well for embedding generation:

```
TYPESENSE_EMBED_MODEL='openai/nomic-embed-text'
TYPESENSE_EMBED_URL='http://127.0.0.1:11434'
TYPESENSE_EMBED_KEY='your key'
TYPESENSE_EMBED_NUM_DIM=768
```

To disable this feature, for example in low memory environment, just provide an empty model:

```
TYPESENSE_EMBED_MODEL=''
```

## Pausing the embeddings during a lot of work

Every change to a book's tags or summary computes its embedding again. Before a big cleanup (re-tagging the library,
writing summaries with an AI client…), pause the embeddings on the **Instance configuration** page:

- Books are still indexed at every change: searches and filters stay up to date.
- Their embedding is not computed again: semantic search and similar books use the former one.
- A red banner on every page reminds administrators that the embeddings are paused, with a button to resume them.

When you are done, resume them and run the full indexation once:

```
bin/console biblioverse:typesense:populate
```

Until it has run, an amber banner reminds you that some embeddings are out of date.
