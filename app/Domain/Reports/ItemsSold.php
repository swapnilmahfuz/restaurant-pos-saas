<?php

namespace App\Domain\Reports;

use App\Domain\Pos\Counter;
use Illuminate\Support\Facades\DB;

/**
 * Items sold at one branch over a period, counted exactly as the dashboard's top-selling list counts them: lines of
 * accepted or refunded orders on bills settled in the period, voids and unpaid bills left out, sandbox and production
 * never mixed. Modifier notes stay inside their item. Each item can list the orders it was sold in.
 */
final class ItemsSold
{
    public const MAX_DAYS = 93;

    private static function lines(Counter $counter, string $from, string $to)
    {
        $branch = $counter->branch;
        [$start, $end] = Period::window($from, $to, $branch->business_day_cutoff ?? '00:00');
        $production = $counter->staff->restaurant->tenant_type === 'production';

        return DB::table('pos_bills as b')->where('b.restaurant_id', $counter->staff->restaurant_id)->where('b.branch_id', $branch->id)
            ->where('b.simulated', ! $production)->whereIn('b.status', ['settled', 'refunded'])->where('b.settled_at', '>=', $start)->where('b.settled_at', '<', $end)
            ->join('pos_orders as o', fn ($join) => $join->on('o.restaurant_id', '=', 'b.restaurant_id')->on('o.bill_id', '=', 'b.id'))->whereIn('o.status', ['accepted', 'refunded'])
            ->join('pos_order_lines as l', fn ($join) => $join->on('l.restaurant_id', '=', 'o.restaurant_id')->on('l.order_id', '=', 'o.id'))
            ->leftJoin('menu_products as mp', fn ($join) => $join->on('mp.restaurant_id', '=', 'l.restaurant_id')->on('mp.id', '=', 'l.product_id'))
            ->leftJoin('menu_categories as mc', fn ($join) => $join->on('mc.restaurant_id', '=', 'mp.restaurant_id')->on('mc.id', '=', 'mp.category_id'));
    }

    /** @return array{items:array<int,array>, categories:array<int,string>, pieces:int, amount:int} */
    public static function report(Counter $counter, string $from, string $to, ?string $category, ?string $search, string $sort, bool $descending): array
    {
        $rows = [];
        foreach (self::lines($counter, $from, $to)->groupBy('l.product_id', 'l.product_name')
            ->selectRaw('MAX(mc.name) as category, l.product_name as name, SUM(l.quantity) as quantity, SUM(l.comp_quantity) as comp, SUM((l.quantity - l.comp_quantity) * l.unit_price_minor) as amount, MAX(CASE WHEN mp.deleted_at IS NULL THEN 0 ELSE 1 END) as gone')->get() as $item) {
            $key = mb_strtolower($item->name);
            $rows[$key] ??= ['name' => $item->name, 'category' => $item->category, 'quantity' => 0, 'comp' => 0, 'amount' => 0, 'deleted' => true];
            $rows[$key]['deleted'] = $rows[$key]['deleted'] && (bool) $item->gone;
            $rows[$key]['quantity'] += (int) $item->quantity;
            $rows[$key]['comp'] += (int) $item->comp;
            $rows[$key]['amount'] += (int) $item->amount;
        }
        $categories = array_values(array_unique(array_filter(array_column($rows, 'category'))));
        sort($categories);
        $rows = array_filter($rows, fn ($row) => ($category === null || $category === '' || ($category === '__none' ? $row['category'] === null : $row['category'] === $category))
            && ($search === null || $search === '' || str_contains(mb_strtolower($row['name']), mb_strtolower($search))));
        $key = ['name' => 'name', 'category' => 'category', 'amount' => 'amount', 'comp' => 'comp'][$sort] ?? 'quantity';
        usort($rows, function ($a, $b) use ($key, $descending) {
            $order = is_string($a[$key] ?? 0) || is_string($b[$key] ?? 0) ? strcmp(mb_strtolower((string) $a[$key]), mb_strtolower((string) $b[$key])) : $a[$key] <=> $b[$key];
            $order = $order ?: $b['quantity'] <=> $a['quantity'] ?: strcmp($a['name'], $b['name']);

            return $descending ? -$order : $order;
        });

        return ['items' => $rows, 'categories' => $categories, 'pieces' => array_sum(array_column($rows, 'quantity')), 'amount' => array_sum(array_column($rows, 'amount'))];
    }

    /** The latest orders an item was sold in during the period. */
    public static function orders(Counter $counter, string $from, string $to, string $name, int $limit = 100)
    {
        return self::lines($counter, $from, $to)->whereRaw('LOWER(l.product_name) = ?', [mb_strtolower($name)])->orderByDesc('b.settled_at')->orderByDesc('o.id')->limit($limit)
            ->get(['o.id as order_id', 'o.order_ref', 'o.collection_token', 'b.id as bill_id', 'b.settled_at', 'l.quantity', 'l.comp_quantity', DB::raw('(l.quantity - l.comp_quantity) * l.unit_price_minor as amount')]);
    }
}
