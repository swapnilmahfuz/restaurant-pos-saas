<?php

namespace App\Support;

/**
 * The ready colours an owner can give a brand. Each has a light and a dark version in public/app.css and
 * bin/make-dark.php, checked for readable text on white and on dark surfaces.
 */
final class BrandColors
{
    public const NAMES = [
        'clay' => 'Clay brown', 'rose' => 'Rose red', 'navy' => 'Deep blue', 'green' => 'Green',
        'purple' => 'Purple', 'orange' => 'Orange', 'teal' => 'Teal', 'slate' => 'Slate grey',
    ];

    public const SWATCH = [
        'clay' => '995940', 'rose' => 'C6283D', 'navy' => '2F5F9E', 'green' => '23815F',
        'purple' => '7A4FB0', 'orange' => 'C4620F', 'teal' => '0F7F86', 'slate' => '4D5B6A',
    ];

    public static function valid(?string $key): string
    {
        return isset(self::NAMES[(string) $key]) ? (string) $key : 'clay';
    }
}
