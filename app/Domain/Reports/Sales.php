<?php

namespace App\Domain\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sales figures. A sale is recognised when its bill is paid (Pay First at payment, Pay Later at settlement). Voided and unpaid
 * bills never count. A refund is recognised once, on the day it is recorded. Sandbox bills never mix with production ones.
 *
 * @phpstan-type Branch array{id:int, name:string, cutoff:string}
 */
final class Sales
{
    public function __construct(private readonly int $restaurant, private readonly bool $production, private readonly array $branches) {}

    private function bills(array $branch, string $from, string $to): Builder
    {
        [$start, $end] = Period::window($from, $to, $branch['cutoff']);

        return DB::table('pos_bills as b')->where('b.restaurant_id', $this->restaurant)->where('b.branch_id', $branch['id'])
            ->where('b.simulated', ! $this->production)->whereIn('b.status', ['settled', 'refunded'])
            ->where('b.settled_at', '>=', $start)->where('b.settled_at', '<', $end);
    }

    private function refunds(array $branch, string $from, string $to): Builder
    {
        [$start, $end] = Period::window($from, $to, $branch['cutoff']);

        return DB::table('pos_payments as p')->join('pos_bills as b', fn ($join) => $join->on('b.restaurant_id', '=', 'p.restaurant_id')->on('b.id', '=', 'p.bill_id'))
            ->where('p.restaurant_id', $this->restaurant)->where('p.branch_id', $branch['id'])->where('p.kind', 'refund')
            ->where('b.simulated', ! $this->production)->where('p.created_at', '>=', $start)->where('p.created_at', '<', $end);
    }

    /** @return array{gross:int, refunds:int, net:int, discount:int, orders:int, bills:int, items:int, average:int, hours:array<int,int>, top:array} */
    public function summary(string $from, string $to): array
    {
        $out = ['gross' => 0, 'refunds' => 0, 'discount' => 0, 'subtotal' => 0, 'vat' => 0, 'sd' => 0, 'service' => 0, 'rounding' => 0, 'orders' => 0, 'bills' => 0, 'items' => 0, 'hours' => array_fill(0, 24, 0), 'top' => []];
        foreach ($this->branches as $branch) {
            $bills = $this->bills($branch, $from, $to);
            $out['gross'] += (int) (clone $bills)->sum('b.settled_total_minor');
            $out['bills'] += (clone $bills)->count();
            $orders = (clone $bills)->join('pos_orders as o', fn ($join) => $join->on('o.restaurant_id', '=', 'b.restaurant_id')->on('o.bill_id', '=', 'b.id'))
                ->whereIn('o.status', ['accepted', 'refunded']);
            $row = (clone $orders)->selectRaw('COALESCE(SUM(o.discount_minor), 0) as discount, COALESCE(SUM(o.subtotal_minor), 0) as subtotal, COALESCE(SUM(o.vat_minor + o.vat_incl_minor), 0) as vat, COALESCE(SUM(o.sd_minor + o.sd_incl_minor), 0) as sd, COALESCE(SUM(o.service_minor + o.service_incl_minor), 0) as service, COALESCE(SUM(o.rounding_minor), 0) as rounding, COUNT(*) as orders')->first();
            foreach (['discount', 'subtotal', 'vat', 'sd', 'service', 'rounding'] as $field) {
                $out[$field] += (int) $row->$field;
            }
            $out['orders'] += (int) $row->orders;
            $lines = (clone $orders)->join('pos_order_lines as l', fn ($join) => $join->on('l.restaurant_id', '=', 'o.restaurant_id')->on('l.order_id', '=', 'o.id'));
            $out['items'] += (int) (clone $lines)->sum('l.quantity');
            foreach ((clone $lines)->leftJoin('menu_products as mp', fn ($join) => $join->on('mp.restaurant_id', '=', 'l.restaurant_id')->on('mp.id', '=', 'l.product_id'))
                ->leftJoin('menu_categories as mc', fn ($join) => $join->on('mc.restaurant_id', '=', 'mp.restaurant_id')->on('mc.id', '=', 'mp.category_id'))
                ->groupBy('l.product_id', 'l.product_name')->selectRaw('MAX(mc.name) as category, l.product_name as name, SUM(l.quantity) as quantity, SUM(l.comp_quantity) as comp, SUM((l.quantity - l.comp_quantity) * l.unit_price_minor) as amount, MAX(CASE WHEN mp.deleted_at IS NULL THEN 0 ELSE 1 END) as gone')->get() as $item) {
                $key = mb_strtolower($item->name);
                $out['top'][$key] ??= ['name' => $item->name, 'category' => $item->category, 'quantity' => 0, 'comp' => 0, 'amount' => 0, 'deleted' => true];
                $out['top'][$key]['deleted'] = $out['top'][$key]['deleted'] && (bool) $item->gone;
                $out['top'][$key]['quantity'] += (int) $item->quantity;
                $out['top'][$key]['comp'] += (int) $item->comp;
                $out['top'][$key]['amount'] += (int) $item->amount;
            }
            foreach ((clone $bills)->get(['b.settled_at', 'b.settled_total_minor']) as $bill) {
                $hour = (int) Carbon::parse($bill->settled_at, 'UTC')->setTimezone(Period::TZ)->format('G');
                $out['hours'][$hour] += (int) $bill->settled_total_minor;
            }
            $out['refunds'] += (int) $this->refunds($branch, $from, $to)->sum('p.amount_minor');
        }
        usort($out['top'], fn ($a, $b) => [$b['quantity'], $b['amount'], $a['name']] <=> [$a['quantity'], $a['amount'], $b['name']]);
        $out['top'] = array_slice($out['top'], 0, 10);
        $out['net'] = $out['gross'] - $out['refunds'];
        $out['average'] = $out['orders'] > 0 ? intdiv($out['gross'], $out['orders']) : 0;

        return $out;
    }

    /**
     * Kitchen state of the orders placed in the period (by business date): still being made, ready to serve, delivered.
     * Voided and cancelled orders are not counted; sandbox and production never mix.
     *
     * @return array{preparing:int, ready:int, delivered:int}
     */
    public function orderStatus(string $from, string $to): array
    {
        $out = ['preparing' => 0, 'ready' => 0, 'delivered' => 0];
        foreach ($this->branches as $branch) {
            $rows = DB::table('pos_orders as o')->join('pos_bills as b', fn ($join) => $join->on('b.restaurant_id', '=', 'o.restaurant_id')->on('b.id', '=', 'o.bill_id'))
                ->where('o.restaurant_id', $this->restaurant)->where('o.branch_id', $branch['id'])->where('b.simulated', ! $this->production)
                ->where('o.status', 'accepted')->whereBetween('o.business_date', [$from, $to])
                ->selectRaw("SUM(CASE WHEN o.delivered_at IS NOT NULL THEN 1 ELSE 0 END) as delivered, SUM(CASE WHEN o.delivered_at IS NULL AND o.preparation_status = 'ready' THEN 1 ELSE 0 END) as ready, SUM(CASE WHEN o.delivered_at IS NULL AND o.preparation_status IN ('queued', 'preparing') THEN 1 ELSE 0 END) as preparing")->first();
            foreach ($out as $key => $_) {
                $out[$key] += (int) ($rows->$key ?? 0);
            }
        }

        return $out;
    }

    /** @return array<string,array{orders:int,amount:int}> bills and money taken per payment method for bills settled in the period */
    public function paymentBreakdown(string $from, string $to): array
    {
        $out = [];
        foreach ($this->branches as $branch) {
            $rows = $this->bills($branch, $from, $to)
                ->join('pos_payments as p', fn ($join) => $join->on('p.restaurant_id', '=', 'b.restaurant_id')->on('p.bill_id', '=', 'b.id'))
                ->where('p.kind', 'payment')->groupBy('p.method')->selectRaw('p.method as method, COUNT(DISTINCT b.id) as orders, SUM(p.amount_minor) as amount')->get();
            foreach ($rows as $row) {
                $out[$row->method]['orders'] = ($out[$row->method]['orders'] ?? 0) + (int) $row->orders;
                $out[$row->method]['amount'] = ($out[$row->method]['amount'] ?? 0) + (int) $row->amount;
            }
        }

        return $out;
    }

    /** @return array{0:array<string,array{orders:int,amount:int}>,1:array<string,array{orders:int,amount:int}>} settled bills and money per order type, and per delivery channel */
    public function typeBreakdown(string $from, string $to): array
    {
        $types = [];
        $channels = [];
        foreach ($this->branches as $branch) {
            $rows = $this->bills($branch, $from, $to)->groupBy('b.order_type', 'b.delivery_channel')
                ->selectRaw('b.order_type as type, b.delivery_channel as channel, COUNT(*) as orders, SUM(b.settled_total_minor) as amount')->get();
            foreach ($rows as $row) {
                $types[$row->type]['orders'] = ($types[$row->type]['orders'] ?? 0) + (int) $row->orders;
                $types[$row->type]['amount'] = ($types[$row->type]['amount'] ?? 0) + (int) $row->amount;
                if ($row->channel) {
                    $channels[$row->channel]['orders'] = ($channels[$row->channel]['orders'] ?? 0) + (int) $row->orders;
                    $channels[$row->channel]['amount'] = ($channels[$row->channel]['amount'] ?? 0) + (int) $row->amount;
                }
            }
        }

        return [$types, $channels];
    }

    /** @return array<string,int> money taken per payment method for bills settled in the period (refunds not netted) */
    public function paymentMix(string $from, string $to): array
    {
        $mix = [];
        foreach ($this->branches as $branch) {
            $rows = $this->bills($branch, $from, $to)
                ->join('pos_payments as p', fn ($join) => $join->on('p.restaurant_id', '=', 'b.restaurant_id')->on('p.bill_id', '=', 'b.id'))
                ->where('p.kind', 'payment')->groupBy('p.method')->selectRaw('p.method as method, SUM(p.amount_minor) as amount')->get();
            foreach ($rows as $row) {
                $mix[$row->method] = ($mix[$row->method] ?? 0) + (int) $row->amount;
            }
        }
        arsort($mix);

        return $mix;
    }

    /** @return array<string, array{gross:int, refunds:int, expenses:int, transfer_loss:int}> per business date, ascending */
    public function daily(string $from, string $to): array
    {
        $days = [];
        $add = function (string $date, string $key, int $amount) use (&$days) {
            $days[$date] ??= ['gross' => 0, 'refunds' => 0, 'expenses' => 0, 'transfer_loss' => 0];
            $days[$date][$key] += $amount;
        };
        foreach ($this->branches as $branch) {
            foreach ($this->bills($branch, $from, $to)->get(['b.settled_at', 'b.settled_total_minor']) as $bill) {
                $add(Period::businessDate($bill->settled_at, $branch['cutoff']), 'gross', (int) $bill->settled_total_minor);
            }
            foreach ($this->refunds($branch, $from, $to)->get(['p.created_at', 'p.amount_minor']) as $refund) {
                $add(Period::businessDate($refund->created_at, $branch['cutoff']), 'refunds', (int) $refund->amount_minor);
            }
            foreach (DB::table('expenses')->where('restaurant_id', $this->restaurant)->where('branch_id', $branch['id'])->where('status', 'active')
                ->whereBetween('expense_date', [$from, $to])->get(['expense_date', 'amount_minor']) as $expense) {
                $add(substr($expense->expense_date, 0, 10), 'expenses', (int) $expense->amount_minor);
            }
            // stock lost in a transfer is a cost of the receiving branch, on the day it was counted in (owner decision)
            [$start, $end] = Period::window($from, $to, $branch['cutoff']);
            foreach (DB::table('transfers as t')->join('transfer_lines as l', fn ($join) => $join->on('l.restaurant_id', '=', 't.restaurant_id')->on('l.transfer_id', '=', 't.id'))
                ->where('t.restaurant_id', $this->restaurant)->where('t.to_branch_id', $branch['id'])->where('t.status', 'received')->where('l.loss_minor', '>', 0)
                ->where('t.received_at', '>=', $start)->where('t.received_at', '<', $end)->get(['t.received_at', 'l.loss_minor']) as $loss) {
                $add(Period::businessDate($loss->received_at, $branch['cutoff']), 'transfer_loss', (int) $loss->loss_minor);
            }
        }
        ksort($days);

        return $days;
    }

    /** P&L rows grouped by day, week, month or year: net sales minus every recorded expense (paid or not) and transfer losses. */
    public function profit(string $from, string $to, string $by): array
    {
        $rows = [];
        foreach ($this->daily($from, $to) as $date => $day) {
            $key = Period::bucket($date, $by);
            $rows[$key] ??= ['period' => $key, 'sales' => 0, 'refunds' => 0, 'expenses' => 0, 'transfer_loss' => 0];
            $rows[$key]['sales'] += $day['gross'];
            $rows[$key]['refunds'] += $day['refunds'];
            $rows[$key]['expenses'] += $day['expenses'];
            $rows[$key]['transfer_loss'] += $day['transfer_loss'];
        }
        ksort($rows);

        return array_values(array_map(fn ($row) => $row + ['net_sales' => $row['sales'] - $row['refunds'], 'profit' => $row['sales'] - $row['refunds'] - $row['expenses'] - $row['transfer_loss']], $rows));
    }

    /** Paid bills with their table and waiter, for the waiter/table sales report. */
    public function byWaiterAndTable(string $from, string $to): array
    {
        $rows = [];
        foreach ($this->branches as $branch) {
            $found = $this->bills($branch, $from, $to)
                ->leftJoin('table_visits as v', fn ($join) => $join->on('v.restaurant_id', '=', 'b.restaurant_id')->on('v.id', '=', 'b.table_visit_id'))
                ->leftJoin('staff as s', fn ($join) => $join->on('s.restaurant_id', '=', 'v.restaurant_id')->on('s.id', '=', 'v.waiter_id'))
                ->leftJoin('dining_tables as t', fn ($join) => $join->on('t.restaurant_id', '=', 'v.restaurant_id')->on('t.id', '=', 'v.table_id'))
                ->get(['b.id', 'b.settled_total_minor', 's.name as waiter', 't.code as table_code']);
            foreach ($found as $bill) {
                $key = $branch['name'].'|'.($bill->waiter ?? '—').'|'.($bill->table_code ?? '—');
                $rows[$key] ??= ['branch' => $branch['name'], 'waiter' => $bill->waiter ?? 'No waiter / counter', 'table' => $bill->table_code ?? 'No table', 'bills' => 0, 'sales' => 0];
                $rows[$key]['bills']++;
                $rows[$key]['sales'] += (int) $bill->settled_total_minor;
            }
        }
        ksort($rows);

        return array_values($rows);
    }

    public function branches(): array
    {
        return $this->branches;
    }
}
