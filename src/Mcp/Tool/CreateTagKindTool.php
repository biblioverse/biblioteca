<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Metadata\Tags\TagEditor;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\SecurityBundle\Security;

class CreateTagKindTool
{
    use LibraryWideChange;

    public function __construct(
        private readonly TagEditor $editor,
        private readonly Security $security,
    ) {
    }

    /**
     * @return array{kind: string, required: bool, single: bool, subtags_only: bool}
     */
    #[McpTool(
        name: 'create_tag_kind',
        description: 'Add a kind of tags (format, genre, place, period…) with its rules, then give it tags with organize_tags. A required kind makes every book without one of its tags need work, so create it when its tags are ready to be given. Kinds are the librarian\'s structure of the library: create one when the user asks for it. Administrators only.',
    )]
    public function __invoke(
        #[Schema(description: 'Name of the kind, as it should be shown')]
        string $name,
        #[Schema(description: 'Every book needs a tag of this kind')]
        bool $required = false,
        #[Schema(description: 'A book has at most one tag of this kind')]
        bool $single = false,
        #[Schema(description: 'Books get the most precise tags of this kind, never a tag that has sub-tags')]
        bool $subtagsOnly = false,
    ): array {
        $this->requireAdmin($this->security);
        try {
            $kind = $this->editor->createKind($name, $required, $single, $subtagsOnly);
        } catch (\InvalidArgumentException $e) {
            throw new ToolCallException($e->getMessage(), previous: $e);
        }

        return ['kind' => $kind->getName(), 'required' => $kind->isRequired(), 'single' => $kind->isSingle(), 'subtags_only' => $kind->isLeafOnly()];
    }
}
