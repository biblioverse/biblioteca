<?php

namespace App\Metadata;

use App\Config\ConfigValue;
use App\Entity\Book;
use App\Entity\User;
use App\Metadata\Quality\LanguageDetector;

/**
 * Which language summaries and tags are expected in: a fixed one (SUMMARY_LANGUAGE), otherwise the book's own language.
 */
class LanguagePolicy
{
    public function __construct(private readonly ConfigValue $config)
    {
    }

    /**
     * @return ?string ISO 639-1 code, null when unknown
     */
    public function forBook(Book $book, ?User $user = null): ?string
    {
        return LanguageDetector::normalize($this->config->resolve('SUMMARY_LANGUAGE'))
            ?? LanguageDetector::normalize($book->getLanguage())
            ?? LanguageDetector::normalize($user?->getLanguage());
    }
}
