<?php

namespace App\Domain\Inventory;

use App\Domain\Pos\Counter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

final class Export
{
    private const LIMIT = 50000;

    private static function money(int $minor): float
    {
        return round($minor / 100, 2);
    }

    private static function qty(int $milli): float
    {
        return round($milli / 1000, 3);
    }

    /** @return array{0:string,1:array<int,string>,2:array<int,array<int,mixed>>} */
    public static function rows(Counter $counter, string $type): array
    {
        $ingredients = Stock::ingredients($counter);
        if ($type === 'stock') {
            $onHand = Stock::onHand($counter);

            return ['Stock on hand', ['Ingredient', 'Unit', 'On hand', 'Cost per kg/l/pc', 'Value', 'Active'], $ingredients->map(function ($i) use ($onHand) {
                $milli = $onHand[$i->id] ?? 0;

                return [$i->name, $i->base_unit, self::qty($milli), self::money((int) $i->cost_minor), self::money(Units::cost([$milli, 1], (int) $i->cost_minor, $i->base_unit)), $i->is_active ? 'yes' : 'no'];
            })->all()];
        }
        if ($type === 'ledger') {
            return ['Stock ledger', ['Time (Dhaka)', 'Ingredient', 'Kind', 'Quantity', 'Unit', 'Cost per kg/l/pc', 'Reason', 'Reference', 'Order', 'By'],
                Stock::ledger($counter, null)->limit(self::LIMIT)->get()->map(fn ($m) => [Carbon::parse($m->created_at, 'UTC')->setTimezone('Asia/Dhaka')->format('Y-m-d H:i'), $m->ingredient, $m->kind,
                    self::qty((int) $m->quantity_milli), $m->base_unit, self::money((int) $m->unit_cost_minor), $m->reason, $m->reference, $m->order_id, $m->staff_name])->all()];
        }
        $restaurant = $counter->staff->restaurant_id;
        $rows = [];
        foreach (DB::table('recipes as r')->leftJoin('menu_products as p', fn ($j) => $j->on('p.restaurant_id', '=', 'r.restaurant_id')->on('p.id', '=', 'r.product_id'))->where('r.restaurant_id', $restaurant)->orderBy('r.name')->get(['r.*', 'p.price_minor']) as $recipe) {
            $version = Recipes::active($restaurant, $counter->branch->id, (int) $recipe->id);
            try {
                $cost = $version ? Recipes::cost($counter, $version) : null;
            } catch (ValidationException) {
                $cost = null;
            }
            $rows[] = [$recipe->name, $recipe->kind, $version?->version_no, $version?->branch_id ? 'this branch' : ($version ? 'all branches' : null), $cost === null ? null : self::money($cost),
                $recipe->price_minor === null ? null : self::money((int) $recipe->price_minor), ($cost !== null && $recipe->price_minor) ? round($cost * 100 / $recipe->price_minor, 1) : null];
        }

        return ['Recipe costs', ['Recipe', 'Kind', 'Approved version', 'Applies to', 'Cost per portion or batch', 'Menu price', 'Food cost %'], $rows];
    }

    public static function write(Counter $counter, string $type): string
    {
        [$name, $header, $rows] = self::rows($counter, $type);
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName(substr($name, 0, 31));
        $writer->addRow(Row::fromValues($header));
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValues(['Branch', $counter->branch->name, 'Costs are estimates at the current standard ingredient costs.']));
        $writer->close();

        return $path;
    }
}
