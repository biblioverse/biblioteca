<?php

declare(strict_types=1);

namespace App\Metadata\Quality;

enum SummaryIssue: string
{
    case Empty = 'empty';
    case Html = 'html';
    case Markdown = 'markdown';
    case Preamble = 'preamble';
    case Refusal = 'refusal';
    case WrongLanguage = 'wrong_language';

    /**
     * The summary must be regenerated.
     */
    public function needsRegeneration(): bool
    {
        return in_array($this, [self::Empty, self::Refusal, self::WrongLanguage], true);
    }
}
