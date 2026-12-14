<?php

namespace App\Domain\Pos;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Menu taxes. The owner makes named rates (VAT, service charge, SD) and picks them per menu item, each inclusive or exclusive.
 *
 * Order of calculation (owner decision): service charge and SD are worked out on the price, then VAT on price + service + SD.
 * Tax is worked out on the full price, before any discount; a discount only lowers what the customer pays.
 * An inclusive tax is already inside the listed price; an exclusive tax is added on top. Everything is exact integer
 * arithmetic (no floats). Each tax is added up for the whole order in millionths of a minor unit and rounded once, half up.
 */
final class Tax
{
    public const KINDS = ['vat' => 'VAT', 'service' => 'Service charge', 'sd' => 'SD'];

    private const SCALE = 1_000_000;

    private const UNIT = 100_000_000;

    public static function rates(int $restaurant)
    {
        return DB::table('tax_rates')->where('restaurant_id', $restaurant)->orderBy('kind')->orderBy('name')->get();
    }

    /** Taxes are calculated automatically once the restaurant has defined at least one rate. Before that, staff type charges by hand. */
    public static function configured(int $restaurant): bool
    {
        return DB::table('tax_rates')->where('restaurant_id', $restaurant)->exists();
    }

    /** @return array<int, array<string, array{bp:int, incl:bool}>> product id => kind => rate */
    public static function profiles(int $restaurant, array $productIds): array
    {
        $out = [];
        foreach (DB::table('product_taxes as pt')->join('tax_rates as r', fn ($join) => $join->on('r.restaurant_id', '=', 'pt.restaurant_id')->on('r.id', '=', 'pt.tax_rate_id'))
            ->where('pt.restaurant_id', $restaurant)->where('r.is_active', true)->whereIn('pt.product_id', $productIds)
            ->get(['pt.product_id', 'r.kind', 'r.rate_bp', 'pt.inclusive']) as $row) {
            $out[(int) $row->product_id][$row->kind] = ['bp' => (int) $row->rate_bp, 'incl' => (bool) $row->inclusive];
        }

        return $out;
    }

    /** floor(price * num / den * 1e6), without overflowing 64-bit integers. */
    private static function scaled(int $price, int $num, int $den): int
    {
        $whole = intdiv($price, $den) * $num;
        $a = ($price % $den) * $num;

        return ($whole + intdiv($a, $den)) * self::SCALE + intdiv(($a % $den) * self::SCALE, $den);
    }

    /**
     * @param  array<int, array{product_id:int, quantity:int, unit_price_minor:int}>  $lines
     * @param  array<int, array<string, array{bp:int, incl:bool}>>  $profiles
     * @return array{vat:int, sd:int, service:int, vat_incl:int, sd_incl:int, service_incl:int, lines:array<int, array{excl:int, incl:int}>}
     */
    public static function calculate(array $lines, array $profiles): array
    {
        $kinds = array_keys(self::KINDS);
        $sum = [];
        $perLine = [];
        foreach ($lines as $i => $line) {
            $price = (int) $line['unit_price_minor'] * (int) $line['quantity'];
            $profile = $profiles[$line['product_id']] ?? [];
            $s = $profile['service']['bp'] ?? 0;
            $d = $profile['sd']['bp'] ?? 0;
            $v = $profile['vat']['bp'] ?? 0;
            $num = ['service' => $s * 10_000, 'sd' => $d * 10_000, 'vat' => $v * (10_000 + $s + $d)];
            $den = self::UNIT;
            foreach ($kinds as $kind) {
                if (isset($profile[$kind]) && $profile[$kind]['incl']) {
                    $den += $num[$kind];
                }
            }
            $perLine[$i] = ['excl' => 0, 'incl' => 0];
            foreach ($kinds as $kind) {
                if (! isset($profile[$kind])) {
                    continue;
                }
                $amount = self::scaled($price, $num[$kind], $den);
                $class = $profile[$kind]['incl'] ? 'incl' : 'excl';
                $sum[$kind][$class] = ($sum[$kind][$class] ?? 0) + $amount;
                $perLine[$i][$class] += $amount;
            }
        }
        $round = fn (int $scaled) => intdiv($scaled + intdiv(self::SCALE, 2), self::SCALE);
        $out = [];
        foreach ($kinds as $kind) {
            $out[$kind] = $round($sum[$kind]['excl'] ?? 0);
            $out[$kind.'_incl'] = $round($sum[$kind]['incl'] ?? 0);
        }
        $excl = self::split($out['vat'] + $out['sd'] + $out['service'], array_column($perLine, 'excl'));
        $incl = self::split($out['vat_incl'] + $out['sd_incl'] + $out['service_incl'], array_column($perLine, 'incl'));
        foreach (array_keys($lines) as $n => $i) {
            $out['lines'][$i] = ['excl' => $excl[$n], 'incl' => $incl[$n]];
        }

        return $out;
    }

    /** Largest-remainder split of a whole amount over weights, so the parts always add up exactly. */
    public static function split(int $amount, array $weights): array
    {
        $weights = array_values($weights);
        $sum = array_sum($weights);
        $parts = array_fill(0, count($weights), 0);
        if ($amount === 0 || $sum === 0) {
            return $parts;
        }
        $remainders = [];
        foreach ($weights as $i => $weight) {
            $whole = intdiv($amount, $sum) * $weight;
            $a = ($amount % $sum) * $weight;
            $parts[$i] = $whole + intdiv($a, $sum);
            $remainders[$i] = $a % $sum;
        }
        arsort($remainders);
        foreach (array_slice(array_keys($remainders), 0, $amount - array_sum($parts)) as $i) {
            $parts[$i]++;
        }

        return $parts;
    }

    public static function save(int $restaurant, ?int $id, array $input): void
    {
        $same = DB::table('tax_rates')->where('restaurant_id', $restaurant)->whereRaw('LOWER(name) = ?', [mb_strtolower($input['name'])])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists();
        if ($same) {
            throw ValidationException::withMessages(['name' => 'A tax rate with this name already exists.']);
        }
        $row = ['name' => $input['name'], 'kind' => $input['kind'], 'rate_bp' => $input['rate_bp'], 'is_active' => (bool) $input['is_active'], 'updated_at' => now()];
        if ($id) {
            abort_unless(DB::table('tax_rates')->where('restaurant_id', $restaurant)->where('id', $id)->update($row), 404);
        } else {
            DB::table('tax_rates')->insert($row + ['restaurant_id' => $restaurant, 'created_at' => now()]);
        }
    }

    /** Replace the taxes of one product. At most one rate per kind. @param array<int, bool> $rates tax rate id => inclusive */
    public static function assign(int $restaurant, int $product, array $rates): void
    {
        $found = DB::table('tax_rates')->where('restaurant_id', $restaurant)->whereIn('id', array_keys($rates))->get()->keyBy('id');
        abort_unless($found->count() === count($rates), 404);
        if ($found->pluck('kind')->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages(['taxes' => 'Pick at most one VAT, one service charge and one SD rate for an item.']);
        }
        DB::table('product_taxes')->where('restaurant_id', $restaurant)->where('product_id', $product)->delete();
        foreach ($rates as $rate => $inclusive) {
            DB::table('product_taxes')->insert(['restaurant_id' => $restaurant, 'product_id' => $product, 'tax_rate_id' => $rate, 'inclusive' => $inclusive]);
        }
    }

    /**
     * The rate row for "this kind at this percentage", created on first use so an owner only types a percentage on the food item.
     * Reuses an active rate of the same kind and size; otherwise adds one named like "VAT 5%".
     */
    public static function rateFor(int $restaurant, string $kind, int $bp): int
    {
        $found = DB::table('tax_rates')->where('restaurant_id', $restaurant)->where('kind', $kind)->where('rate_bp', $bp)->where('is_active', true)->orderBy('id')->value('id');
        if ($found) {
            return (int) $found;
        }
        $pct = rtrim(rtrim(number_format($bp / 100, 2, '.', ''), '0'), '.');
        $name = self::KINDS[$kind].' '.$pct.'%';
        $n = 1;
        while (DB::table('tax_rates')->where('restaurant_id', $restaurant)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
            $name = self::KINDS[$kind].' '.$pct.'% ('.++$n.')';
        }

        return (int) DB::table('tax_rates')->insertGetId(['restaurant_id' => $restaurant, 'name' => $name, 'kind' => $kind, 'rate_bp' => $bp, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
}
