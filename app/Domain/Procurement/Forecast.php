<?php

namespace App\Domain\Procurement;

use App\Domain\Inventory\Stock;
use App\Domain\Inventory\Units;
use App\Domain\Pos\Counter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Transparent reorder recommendations. The demand baseline for a day is the average consumption recorded in the branch's stock
 * ledger on the same weekday over the last 8 weeks (owner decision D45; a weekday with fewer than 2 past days uses the overall
 * average), adjusted by the demand notes staff entered (promotions, seasons, weather). Nothing is hidden: every row lists its assumptions and a confidence level. Forecasts are
 * estimates, so these figures use plain arithmetic; no stock or money record is ever written from them.
 */
final class Forecast
{
    public const WINDOW = 56;

    public const DEFAULT_LEAD = 2;

    public const COVER_DAYS = 7;

    public const STATUS = ['stockout' => 'Stockout risk', 'order_now' => 'Order now', 'reorder_soon' => 'Reorder soon', 'ok' => 'OK', 'no_data' => 'No sales data yet'];

    private const RANK = ['no_data' => 0, 'ok' => 0, 'reorder_soon' => 1, 'order_now' => 2, 'stockout' => 3];

    /** @return array<int,int> ingredient id => urgency rank, used to tell how warnings moved */
    public static function ranks(Counter $counter): array
    {
        return collect(self::run($counter))->mapWithKeys(fn ($row) => [$row['ingredient']->id => self::RANK[$row['status']]])->all();
    }

    /** @return array<int,array<string,mixed>> */
    public static function run(Counter $counter): array
    {
        $restaurant = $counter->staff->restaurant_id;
        $today = Carbon::now('Asia/Dhaka')->startOfDay();
        $since = $today->copy()->subDays(self::WINDOW)->utc();
        $usage = [];
        foreach ($counter->rows('stock_movements')->whereIn('kind', ['consumption', 'reversal'])->where('created_at', '>=', $since)->get(['ingredient_id', 'quantity_milli', 'created_at']) as $row) {
            $day = Carbon::parse($row->created_at, 'UTC')->setTimezone('Asia/Dhaka')->toDateString();
            $usage[$row->ingredient_id][$day] = ($usage[$row->ingredient_id][$day] ?? 0) - (int) $row->quantity_milli;
        }
        $onHand = Stock::onHand($counter);
        $incoming = DB::table('purchase_order_lines as l')->join('purchase_orders as o', fn ($j) => $j->on('o.restaurant_id', '=', 'l.restaurant_id')->on('o.id', '=', 'l.purchase_order_id'))
            ->where('l.restaurant_id', $restaurant)->where('l.branch_id', $counter->branch->id)->whereIn('o.status', ['ordered', 'partial'])
            ->selectRaw('l.ingredient_id, SUM(l.ordered_milli - l.received_milli) as open')->groupBy('l.ingredient_id')->pluck('open', 'ingredient_id');
        $safety = $counter->rows('branch_ingredient_settings')->pluck('safety_milli', 'ingredient_id');
        $preferred = SupplierPlan::onDate($counter, $today);
        $events = $counter->rows('demand_events')->where('is_active', true)->where('ends_on', '>=', $today->toDateString())->get();

        $factor = function (Carbon $date) use ($events) {
            $f = 1.0;
            foreach ($events as $event) {
                if ($event->starts_on <= $date->toDateString() && $event->ends_on >= $date->toDateString()) {
                    $f *= $event->factor_bp / 10000;
                }
            }

            return $f;
        };

        $rows = [];
        foreach (DB::table('ingredients')->where('restaurant_id', $restaurant)->where('is_active', true)->orderBy('name')->get() as $ingredient) {
            $days = $usage[$ingredient->id] ?? [];
            $have = (int) ($onHand[$ingredient->id] ?? 0);
            $open = (int) ($incoming[$ingredient->id] ?? 0);
            $item = $preferred->get($ingredient->id);
            $lead = $item ? (int) $item->lead_days : self::DEFAULT_LEAD;
            $buffer = (int) ($safety[$ingredient->id] ?? 0);
            $assumptions = [];

            $first = $days ? Carbon::parse(min(array_keys($days)), 'Asia/Dhaka')->startOfDay() : null;
            $start = $first ? $first->max($today->copy()->subDays(self::WINDOW)) : null;
            $observed = $start ? max(0, (int) $start->diffInDays($today)) : 0;      // whole days before today
            $avg = 0.0;
            $weekday = array_fill(0, 7, 0.0);
            $sameDays = 0;
            if ($observed > 0) {
                $sum = 0;
                $bySum = array_fill(0, 7, 0);
                $byCount = array_fill(0, 7, 0);
                for ($d = $start->copy(); $d->lt($today); $d->addDay()) {
                    $v = $days[$d->toDateString()] ?? 0;
                    $sum += $v;
                    $bySum[$d->dayOfWeek] += $v;
                    $byCount[$d->dayOfWeek]++;
                }
                $avg = $sum / $observed;
                foreach (range(0, 6) as $w) {
                    $same = $byCount[$w] >= 2;
                    $weekday[$w] = $same ? $bySum[$w] / $byCount[$w] : $avg;
                    $sameDays += $same ? 1 : 0;
                }
                $assumptions[] = sprintf('Average use %s per day over the last %d days', Units::show((int) round($avg), $ingredient->base_unit), $observed);
                $assumptions[] = $sameDays === 7 ? 'Each day uses the average of the same weekday over the last 8 weeks' : "Same-weekday averages used for {$sameDays} of 7 weekdays; the others use the overall average (a weekday needs 2 past days)";
            }
            $demand = function (int $from, int $count) use ($weekday, $factor, $today) {
                $total = 0.0;
                for ($i = $from; $i < $from + $count; $i++) {
                    $date = $today->copy()->addDays($i);
                    $total += $weekday[$date->dayOfWeek] * $factor($date);
                }

                return $total;
            };
            foreach ($events as $event) {
                $assumptions[] = ucfirst($event->kind).': '.$event->label.' ('.($event->factor_bp / 100).'% demand, '.$event->starts_on.' to '.$event->ends_on.')';
            }
            $assumptions[] = $item ? "Lead time {$lead} days from {$item->supplier}" : "No preferred supplier: assuming {$lead} days lead time";
            if ($buffer > 0) {
                $assumptions[] = 'Safety buffer '.Units::show($buffer, $ingredient->base_unit);
            }
            if ($open > 0) {
                $assumptions[] = 'Already ordered and not yet received: '.Units::show($open, $ingredient->base_unit);
            }

            $confidence = $observed >= 56 ? 'high' : ($observed >= 14 ? 'medium' : ($observed > 0 ? 'low' : 'none'));
            $status = 'no_data';
            $orderOn = null;
            $quantity = 0;
            if ($avg > 0) {
                $available = $have + $open;
                $leadNeed = $demand(0, $lead) + $buffer;
                $status = $have < $demand(0, $lead) ? 'stockout' : ($available < $leadNeed ? 'order_now' : ($available < $demand(0, $lead + 3) + $buffer ? 'reorder_soon' : 'ok'));
                for ($k = 0; $k <= 30; $k++) {
                    if ($available - $demand(0, $k + $lead) < $buffer) {
                        $orderOn = $today->copy()->addDays($k);
                        break;
                    }
                }
                $target = $demand(0, $lead + self::COVER_DAYS) + $buffer - $available;
                if ($target > 0 && $status !== 'ok') {
                    $pack = $item ? max(1, (int) $item->pack_milli) : 1000;
                    $packs = max($item ? (int) $item->min_packs : 1, (int) ceil($target / $pack));
                    $quantity = $packs * $pack;
                }
            }
            $rows[] = compact('ingredient', 'have', 'open', 'item', 'lead', 'buffer', 'avg', 'confidence', 'status', 'quantity', 'assumptions') + ['order_on' => $orderOn?->toDateString()];
        }

        return $rows;
    }
}
