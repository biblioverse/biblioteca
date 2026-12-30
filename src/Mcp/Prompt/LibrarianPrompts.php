<?php

declare(strict_types=1);

namespace App\Mcp\Prompt;

use Mcp\Capability\Attribute\McpPrompt;
use Mcp\Capability\Attribute\Schema;

/**
 * Ready-made workflows for MCP clients.
 */
class LibrarianPrompts
{
    private const string SUMMARY_RULES = <<<'TXT'
        Rules for summaries:
        - Use only what get_book's "book_file" says about this book (publisher description, subjects, opening text). When it says too little, search the web for this exact book and volume (use the ISBN) if you can; otherwise skip the book instead of guessing.
        - Write in the language get_book gives ("write_in_language"), one or two paragraphs of plain text: no markdown, no title, no "Here is a summary".
        - Start with the story or the subject. Describe the premise, the setting and the main characters or the topic. No opinion, no marketing superlatives, no spoiler beyond the premise.
        TXT;

    #[McpPrompt(name: 'write_summaries', description: 'Write the missing or problematic summaries of the library, from the books\' own sources')]
    public function writeSummaries(
        #[Schema(description: 'How many books to handle')]
        int $count = 10,
        #[Schema(enum: ['missing_summary', 'problematic_summary'])]
        string $problem = 'problematic_summary',
    ): array {
        return ['user' => <<<TXT
            You are helping to catalogue my ebook library (Biblioteca MCP server).
            Handle {$count} books: call list_books_needing_work with problem "{$problem}", then for each book call get_book, write a summary following the rules below, and call update_summary. If update_summary refuses a summary, fix it as the error says. Leave verified books alone.

            {$this->rules()}

            At the end, list the books you updated and the ones you skipped, with why.
            TXT];
    }

    #[McpPrompt(name: 'tag_books', description: 'Tag the books that have no tags or whose tags break the rules, reusing the tags of the library')]
    public function tagBooks(
        #[Schema(description: 'How many books to handle')]
        int $count = 20,
    ): array {
        return ['user' => <<<TXT
            You are helping to catalogue my ebook library (Biblioteca MCP server).
            First call list_tag_kinds to learn the kinds of tags and their rules, and list_tags with a high limit to learn the existing tags, their kind and their parent. Then call list_books_needing_work with problem "missing_tags", then with problem "tag_issues", and handle {$count} books: for each one, call get_book and call update_tags.
            Give each book a tag of every required kind (only one of a single kind) and 2 to 5 more about the themes, setting, period, form (novel, comic, manga, essay…) and audience. Never give a tag marked use_subtags: give its most precise sub-tag. Check the tag_issues of the answer and fix them.
            Reuse existing tags with their exact spelling; create a new tag only when none fits. Write tags in the language get_book gives. Never use the title, the series or an author as a tag. Skip books you can't describe from the book file or a web search for this exact book.
            TXT];
    }

    #[McpPrompt(name: 'organize_tags', description: 'Give the tags a kind and nest the precise ones under broader parents')]
    public function organizeTags(): array
    {
        return ['user' => <<<'TXT'
            You are helping to organise the tags of my ebook library (Biblioteca MCP server).
            Call list_tag_kinds, then list_tags with kind "none" and a high limit: these tags have no kind yet. Give each one a kind with organize_tags, by batches. Then look at each kind with list_tags: when several precise tags share a broader subject ("Urban Fantasy", "High Fantasy"), nest them under a parent ("Fantasy") with organize_tags; searching a parent finds the books of its sub-tags, and in a kind of sub-tags only (subtags_only), books get the sub-tags. Keep the tree shallow (two levels, three at most) and don't create a parent for a single sub-tag.
            Tags that mean the same thing should be merged (merge_tags), not nested. Leave a tag without kind when none fits and tell me.
            First show me the plan (kinds, then the parents with their sub-tags) as tables and wait for my go before applying it. Finish with what you changed and the tags you left aside.
            TXT];
    }

    #[McpPrompt(name: 'harmonize_tags', description: 'Merge duplicate tags (synonyms, translations, typos, singular/plural) and remove meaningless ones')]
    public function harmonizeTags(): array
    {
        return ['user' => <<<'TXT'
            You are helping to tidy the tags of my ebook library (Biblioteca MCP server).
            Call list_tags with a high limit to see every tag and how many books use it. Group the tags that mean the same thing: synonyms, translations, typos, singular and plural, "Sci-Fi" and "Science-fiction", a broad tag and its needless variants ("Fiction - Fantasy" and "Fantasy"). For each group, keep the most used or clearest spelling, in the language of most of the library, and call merge_tags. Call remove_tags for tags that carry no meaning ("General", "Ebook", "Fiction") or that are an author, a title or a series.
            Don't merge tags that are only related ("Fantasy" and "Science-fiction" stay apart). First show me the merges and removals you plan, as a table, with the book counts from a dryRun call, and wait for my go before applying them. Finish with what you changed and how many books each change touched.
            TXT];
    }

    #[McpPrompt(name: 'harmonize_authors', description: 'Merge the different spellings of the same author')]
    public function harmonizeAuthors(): array
    {
        return ['user' => <<<'TXT'
            You are helping to tidy the authors of my ebook library (Biblioteca MCP server).
            Call list_authors with a high limit: it is sorted by name, but variants can be far apart ("Tolkien", "J R R Tolkien", "Tolkien, J.R.R.", "John Ronald Reuel Tolkien"), so also look for the same last name, initials, accents, inverted names, typos and transliterations ("Dostoevsky", "Dostoïevski").
            For each group, keep the full, usual spelling, "Firstname Lastname" (prefer the one used by most books). When two names could be different people (same last name, different first names), check their books with search_books and leave them apart unless you are sure.
            First show me the merges you plan, as a table with the book counts from a dryRun call, and wait for my go before applying them. Finish with what you changed and how many books each merge touched.
            TXT];
    }

    #[McpPrompt(name: 'harmonize_series', description: 'Find series written in several ways and books with a wrong or missing position in their series')]
    public function harmonizeSeries(
        #[Schema(description: 'A series name to start from; empty to look through the library')]
        string $name = '',
    ): array {
        $start = $name === '' ? 'Call list_series with a high limit' : sprintf('Call list_series with contains "%s"', $name);

        return ['user' => <<<TXT
            You are helping to tidy my ebook library (Biblioteca MCP server).
            {$start} and find series written in different ways (accents, typos, translated or abbreviated names, "The" or not). For each group, choose the most complete and correct spelling, show me the merges you plan as a table with the book counts from a dryRun call of merge_series, and wait for my go before applying them.
            Then look with search_books at the series' books for wrong or missing positions, and fix them with update_metadata. Only make changes you are sure of, and leave verified books alone unless asked. Finish with a short list of what you changed.
            TXT];
    }

    #[McpPrompt(name: 'find_missing_books', description: 'Find which volumes the series of the library lack, and record them as books to find')]
    public function findMissingBooks(
        #[Schema(description: 'A series name; empty to go through the series with missing numbers')]
        string $serie = '',
        #[Schema(description: 'How many series to handle, when no series is given')]
        int $count = 10,
    ): array {
        $start = $serie === ''
            ? sprintf('Call list_missing_books: its "gaps" are the series with missing numbers. Handle %d of them.', $count)
            : sprintf('Call list_missing_books with serie "%s" to see what is already recorded and its missing numbers.', $serie);

        return ['user' => <<<TXT
            You are helping me complete the series of my ebook library (Biblioteca MCP server).
            {$start}
            For each series, call search_books with the filter "series" (every page) to learn the volumes I have: their titles, authors, language and numbering. Then search the web for the list of volumes of this series, in the language and edition of my books, and compare: the missing numbers, and the volumes published after the last one I have.
            Record the volumes I lack with add_missing_books: position in the numbering of my library, title, authors as my library writes them, and the publisher, year and ISBN when a source gives them. Say in the note which edition it is and where the information comes from.
            Only record volumes a source confirms: no volume that is only announced, no omnibus or box set of volumes I have. When my numbering does not match the one you find (a book with a wrong position, another edition), don't record anything for this series and tell me instead.
            Finish with a table of the volumes to find, by series, and the series you left aside, with why.
            TXT];
    }

    private function rules(): string
    {
        return self::SUMMARY_RULES;
    }
}
