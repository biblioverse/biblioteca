<?php

declare(strict_types=1);

namespace App\Twig\Extension;

use Twig\Attribute\AsTwigFilter;

/**
 * The menus (src/Menu/MenuBuilder.php) name Bootstrap Icons, the new UI uses Lucide through ux_icon().
 */
class LucideIconExtension
{
    private const array MAP = [
        'book-fill' => 'book-open',
        'bookmark' => 'bookmark',
        'bookmark-heart-fill' => 'bookmark-check',
        'bookmark-x-fill' => 'bookmark-x',
        'check-circle-fill' => 'circle-check',
        'hourglass-split' => 'hourglass',
        'question-circle' => 'circle-dashed',
        'book-missing' => 'book-dashed',
        'book-half' => 'library',
        'bookshelf' => 'library-big',
        'box-arrow-right' => 'log-out',
        'building' => 'building-2',
        'calendar2-week' => 'calendar-days',
        'cloud-arrow-up-fill' => 'cloud-upload',
        'collection-fill' => 'layers',
        'envelope-fill' => 'mail',
        'feather' => 'feather',
        'person-gear' => 'user-cog',
        'folder-sync' => 'folder-sync',
        'collection-gear' => 'layers-2',
        'funnel-fill' => 'funnel',
        'gear-fill' => 'settings',
        'hdd-stack' => 'hard-drive',
        'house-fill' => 'house',
        'list-task' => 'list-checks',
        'patch-question-fill' => 'badge-help',
        'pencil' => 'pencil',
        'pencil-square' => 'square-pen',
        'people-fill' => 'users',
        'person-fill' => 'user',
        'plug-fill' => 'plug',
        'plus-lg' => 'plus',
        'rss-fill' => 'rss',
        'search' => 'search',
        'sliders' => 'sliders-horizontal',
        'tablet' => 'tablet',
        'tags-fill' => 'tags',
    ];

    #[AsTwigFilter('lucide')]
    public static function lucide(?string $bootstrapIcon): string
    {
        return 'lucide:'.(self::MAP[$bootstrapIcon ?? ''] ?? 'circle');
    }
}
