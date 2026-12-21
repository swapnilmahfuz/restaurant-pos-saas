<?php

namespace App\Domain\Pos;

/** Text size of the printed slips. Sizes are percentages in steps of 5 and become CSS classes (the page may not carry inline styles). */
final class SlipSize
{
    public const MIN = 50;

    public const MAX = 160;

    public const FIELDS = ['kot_item_pct', 'kot_token_pct', 'kot_text_pct', 'receipt_text_pct', 'receipt_token_pct'];

    public static function clamp(mixed $value): int
    {
        $value = (int) round(((int) $value) / 5) * 5;

        return max(self::MIN, min(self::MAX, $value ?: 100));
    }

    /** CSS classes for the kitchen token article. */
    public static function kitchen(object $branch): string
    {
        return 'ki-'.self::clamp($branch->kot_item_pct ?? 100).' tk-'.self::clamp($branch->kot_token_pct ?? 100).' tx-'.self::clamp($branch->kot_text_pct ?? 100);
    }

    /** CSS classes for the money receipt. */
    public static function receipt(object $branch): string
    {
        return 'tx-'.self::clamp($branch->receipt_text_pct ?? 100).' tk-'.self::clamp($branch->receipt_token_pct ?? 100);
    }
}
