<?php

declare(strict_types=1);

use App\Entity\Book;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $config = [
        'typesense' => [
            'uri' => '%env(resolve:TYPESENSE_URL)%',
            'key' => '%env(resolve:TYPESENSE_KEY)%',
        ],
        'collections' => [
            'books' => [
                // Tests get their own collection, so running them never replaces the dev index
                'name' => $containerConfigurator->env() === 'test' ? 'books_test' : 'books',
                'entity' => Book::class,
                'mapping' => [
                    'fields' => [
                        'id' => [
                            'name' => 'id',
                            'type' => 'string',
                        ],
                        'title' => [
                            'name' => 'title',
                            'type' => 'string',
                        ],
                        // "Astérix #5" for a volume-only title ("T05"): finds it when searching "asterix 5"
                        'display_title' => [
                            'entity_attribute' => 'displayTitle',
                            'name' => 'display_title',
                            'type' => 'string',
                        ],
                        'sortable_id' => [
                            'entity_attribute' => 'id',
                            'name' => 'sortable_id',
                            'type' => 'int32',
                        ],
                        'publisher' => [
                            'name' => 'publisher',
                            'type' => 'string',
                            'optional' => true,
                            'facet' => true,
                        ],
                        'serie' => [
                            'name' => 'serie',
                            'type' => 'string',
                            'optional' => true,
                            'facet' => true,
                        ],
                        'summary' => [
                            'name' => 'summary',
                            'type' => 'string',
                            'optional' => true,
                        ],
                        'serieIndex' => [
                            'name' => 'serieIndex',
                            'type' => 'float',
                            'optional' => true,
                        ],
                        'extension' => [
                            'name' => 'extension',
                            'type' => 'string',
                            'facet' => true,
                        ],
                        'authors' => [
                            'name' => 'authors',
                            'type' => 'string[]',
                            'facet' => true,
                        ],
                        'verified' => [
                            'name' => 'verified',
                            'type' => 'bool',
                            'facet' => true,
                        ],
                        'tags' => [
                            'name' => 'tags',
                            'type' => 'string[]',
                            'facet' => true,
                            'optional' => true,
                        ],
                        // The tags and their parent tags: filtering on a parent finds the books of its sub-tags
                        'tag_paths' => [
                            'name' => 'tag_paths',
                            'type' => 'string[]',
                            'facet' => true,
                            'optional' => true,
                            'entity_attribute' => 'tagPaths',
                        ],
                        // What is wrong with the tags: parent, missing, several, unsorted (TagCatalog::marks())
                        // Kinds of the book's tags: readers limited to some tags may see the books without a tag of a kind (BookAccess)
                        'tag_kinds' => [
                            'name' => 'tag_kinds',
                            'type' => 'string[]',
                            'optional' => true,
                            'entity_attribute' => 'tagKinds',
                        ],
                        // Library of the book: filter of the search, and readers limited to some libraries (BookAccess)
                        'library_id' => [
                            'name' => 'library_id',
                            'type' => 'string',
                            'facet' => true,
                            'optional' => true,
                            'entity_attribute' => 'libraryId',
                        ],
                        'tag_marks' => [
                            'name' => 'tag_marks',
                            'type' => 'string[]',
                            'facet' => true,
                            'optional' => true,
                            'entity_attribute' => 'tagMarks',
                        ],
                        'tags_empty' => [
                            'name' => 'tags_empty',
                            'type' => 'bool',
                            'facet' => true,
                            'entity_attribute' => 'isTagsEmpty',
                        ],
                        'summary_empty' => [
                            'name' => 'summary_empty',
                            'type' => 'bool',
                            'facet' => true,
                            'entity_attribute' => 'isSummaryEmpty',
                        ],
                        'updated' => [
                            'name' => 'updated',
                            'type' => 'int64',
                        ],
                        'user.read' => [
                            'name' => 'read',
                            'optional' => true,
                            'type' => 'int32[]',
                            'facet' => true,
                            'entity_attribute' => 'users.read',
                        ],
                        'user.hidden' => [
                            'name' => 'hidden',
                            'optional' => true,
                            'type' => 'int32[]',
                            'entity_attribute' => 'users.hidden',
                        ],
                        'user.favorite' => [
                            'name' => 'favorite',
                            'optional' => true,
                            'type' => 'int32[]',
                            'facet' => true,
                            'entity_attribute' => 'users.favorite',
                        ],
                    ],
                    'default_sorting_field' => 'sortable_id',
                    'symbols_to_index' => ['+', '#', '@', '_'],
                    'token_separators' => [' ', '-', "'"],
                ],
            ],
        ],
    ];

    // Conditional embedding
    // We check if the required environment variables are present and not empty
    // We use getenv() as a fallback because $_ENV might not be populated depending on variables_order in php.ini
    $embedModel = $_ENV['TYPESENSE_EMBED_MODEL'] ?? $_SERVER['TYPESENSE_EMBED_MODEL'] ?? getenv('TYPESENSE_EMBED_MODEL') ?: null;

    if ($embedModel) {
        // What the embedding is computed from: the tags and the summary. Left out of the updates while an admin paused
        // the embeddings (EmbeddingPause): Typesense then keeps the embedding it has.
        $config['collections']['books']['mapping']['fields']['embedding_source'] = [
            'name' => 'embedding_source',
            'type' => 'string',
            'optional' => true,
            'index' => false,
            'entity_attribute' => 'embeddingSource',
        ];
        $config['collections']['books']['mapping']['fields']['embedding'] = [
            'name' => 'embedding',
            'type' => 'float[]',
            'index' => true,
            'mapped' => false,
            'numDim' => '%TYPESENSE_EMBED_NUM_DIM%',
            'embed' => [
                // Content only: names and volume titles ("T03") would make similar books "same author" or "same volume number"
                'from' => ['embedding_source'],
                'model_config' => [
                    'model_name' => '%TYPESENSE_EMBED_MODEL%',
                    'api_key' => '%TYPESENSE_EMBED_KEY%',
                    'url' => '%TYPESENSE_EMBED_URL%',
                ],
            ],
        ];
    }

    $containerConfigurator->extension('biblioverse_typesense', $config);

    if ($containerConfigurator->env() === 'test') {
        $containerConfigurator->extension('biblioverse_typesense', [
            'auto_update' => false,
        ]);
    }
};
