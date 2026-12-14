<?php

namespace App\Domain\Inventory;

use Illuminate\Validation\ValidationException;

/**
 * Units and exact quantity maths. Stock is kept as integers in thousandths of the base unit (g, ml or pc), so 1.5 kg is
 * 1 500 000. Costs are minor units per kg, per l or per pc. Nothing here uses floating point.
 */
final class Units
{
    /** unit => [base unit, how many base units one of it holds] */
    public const UNITS = ['g' => ['g', 1], 'kg' => ['g', 1000], 'ml' => ['ml', 1], 'l' => ['ml', 1000], 'pc' => ['pc', 1], 'dozen' => ['pc', 12]];

    public const BASES = ['g' => 'Weight (grams)', 'ml' => 'Volume (millilitres)', 'pc' => 'Pieces'];

    public static function allowed(string $base): array
    {
        return array_keys(array_filter(self::UNITS, fn ($unit) => $unit[0] === $base));
    }

    /** Parses a quantity typed in any unit of the base into thousandths of the base unit. Up to 3 decimals, never zero or negative. */
    public static function milli(string $input, string $unit, string $base, string $field = 'quantity', bool $allowZero = false): int
    {
        $input = trim($input);
        if (! isset(self::UNITS[$unit]) || self::UNITS[$unit][0] !== $base || ! preg_match('/\A\d{1,9}(\.\d{1,3})?\z/', $input)) {
            throw ValidationException::withMessages([$field => 'Enter a quantity with up to 3 decimals in '.implode(', ', self::allowed($base)).'.']);
        }
        [$whole, $fraction] = array_pad(explode('.', $input), 2, '');
        $thousandths = (int) $whole * 1000 + (int) str_pad($fraction, 3, '0');
        if ($thousandths === 0 && ! $allowZero) {
            throw ValidationException::withMessages([$field => 'The quantity must be more than zero.']);
        }

        return $thousandths * self::UNITS[$unit][1];
    }

    /** "1 250 g", "0.5 pc": the amount in the base unit with trailing zeros trimmed. */
    public static function show(int $milli, string $base): string
    {
        $sign = $milli < 0 ? '-' : '';
        $milli = abs($milli);
        $text = intdiv($milli, 1000).'.'.str_pad((string) ($milli % 1000), 3, '0', STR_PAD_LEFT);

        return $sign.rtrim(rtrim($text, '0'), '.').' '.$base;
    }

    /** What the cost is quoted per: kg, l or pc. */
    public static function per(string $base): string
    {
        return ['g' => 'kg', 'ml' => 'l', 'pc' => 'pc'][$base];
    }

    /** Divisor turning (thousandths of base) x (cost per kg/l/pc) into minor units. */
    public static function divisor(string $base): int
    {
        return $base === 'pc' ? 1000 : 1_000_000;
    }

    /** Cost of an exact fraction of thousandths, rounded half up once. @param array{0:int,1:int} $fraction */
    public static function cost(array $fraction, int $costMinor, string $base): int
    {
        return self::round(self::mul($fraction, [$costMinor, self::divisor($base)]));
    }

    // ------------------------------------------------------------------ fractions [numerator, denominator]

    public static function frac(int $n, int $d = 1): array
    {
        $g = self::gcd(abs($n), $d);

        return $g > 1 ? [intdiv($n, $g), intdiv($d, $g)] : [$n, $d];
    }

    public static function mul(array $a, array $b): array
    {
        return self::checked($a[0] * $b[0], $a[1] * $b[1]);
    }

    public static function add(array $a, array $b): array
    {
        return self::checked($a[0] * $b[1] + $b[0] * $a[1], $a[1] * $b[1]);
    }

    /** Rounds half up (away from zero for negatives) to an integer. */
    public static function round(array $a): int
    {
        $n = $a[0];
        $d = $a[1];

        return $n >= 0 ? intdiv(2 * $n + $d, 2 * $d) : -intdiv(2 * -$n + $d, 2 * $d);
    }

    private static function checked(int|float $n, int|float $d): array
    {
        if (is_float($n) || is_float($d)) {
            throw ValidationException::withMessages(['recipe' => 'This recipe is too deeply nested to calculate exactly.']);
        }

        return self::frac($n, $d);
    }

    private static function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return max($a, 1);
    }
}
