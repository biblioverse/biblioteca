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

    #[McpPrompt(name: 'tag_books', description: 'Tag the books that have no tags, reusing the tags of the library')]
    public function tagBooks(
        #[Schema(description: 'How many books to handle')]
        int $count = 20,
    ): array {
        return ['user' => <<<TXT
            You are helping to catalogue my ebook library (Biblioteca MCP server).
            First call list_tags to learn the existing tags. Then call list_books_needing_work with problem "missing_tags" and handle {$count} books: for each one, call get_book and call update_tags with a genre and 3 to 6 tags about the themes, setting, period, form (novel, comic, manga, essay…) and audience.
            Reuse existing tags with their exact spelling; create a new tag only when none fits. Write tags in the language get_book gives. Never use the title, the series or an author as a tag. Skip books you can't describe from the book file or a web search for this exact book.
            TXT];
    }

    #[McpPrompt(name: 'classify_books', description: 'Classify the books that have no Thema code, with the book trade classification')]
    public function classifyBooks(
        #[Schema(description: 'How many books to handle')]
        int $count = 50,
    ): array {
        return ['user' => <<<TXT
            You are helping to classify my ebook library with Thema, the book trade classification (Biblioteca MCP server).
            First learn the codes: call get_thema_outline with branch "F" (fiction) and branch "X" (comics, graphic novels, manga), depth 2, and get_thema_outline without branch to see the other subjects. Then call list_unclassified_books and handle {$count} books, by pages of 20 or so; for each page call classify_books once with all its books.
            For each book:
            - one to three subject codes, the most specific that fit, the main subject first: a police procedural is FFP, not just F or FF; a shōnen manga is XAMG; a non-fiction book takes the subject it is about;
            - comics and manga: their form (XA…) and, when clear, their genre (XQ…);
            - optional qualifiers, only when obvious: the place where the story takes place (1…), the period (3…), the interest age for children's and young adult books (5A…);
            - when the title, tags and summary are not enough, call get_book; when unsure of a code, call find_thema_codes or get_thema_outline on its branch; skip the book rather than guess.
            Use only codes the tools returned. Leave verified books alone.
            At the end, give the number of books classified, the codes used most, and the books you skipped, with why.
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

    private function rules(): string
    {
        return self::SUMMARY_RULES;
    }
}
