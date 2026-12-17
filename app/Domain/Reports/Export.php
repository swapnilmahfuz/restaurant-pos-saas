<?php

namespace App\Domain\Reports;

use App\Domain\Pos\Counter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/** Server-side Excel reports. Amounts are written as numbers in major units (minor / 100). */
final class Export
{
    public const TYPES = [
        'orders' => 'Orders', 'sales' => 'Daily sales', 'items' => 'Items sold', 'payments' => 'Payments and refunds',
        'expenses' => 'Expenses', 'cash' => 'Cash closings', 'waiters' => 'Waiter and table sales', 'pnl' => 'Profit and loss', 'summary' => 'Sales summary', 'reservations' => 'Reservations and advances',
    ];

    private const LIMIT = 50000;

    private static function money(int|string|null $minor): float
    {
        return round(((int) $minor) / 100, 2);
    }

    /** @return array{0:array<int,string>,1:iterable<array<int,mixed>>} header and rows */
    public static function rows(string $type, Sales $sales, Counter $counter, string $from, string $to): array
    {
        $restaurant = $counter->staff->restaurant_id;
        $branches = collect($sales->branches());
        $production = $counter->staff->restaurant->tenant_type === 'production';

        return match ($type) {
            'orders' => [
                ['Branch', 'Business date', 'Order no.', 'Bill', 'Status', 'Kitchen', 'Table', 'Token', 'Subtotal', 'Discount', 'VAT', 'SD', 'Service', 'Total', 'Created (Dhaka)'],
                $branches->flatMap(fn ($branch) => DB::table('pos_orders as o')->join('pos_bills as b', fn ($join) => $join->on('b.restaurant_id', '=', 'o.restaurant_id')->on('b.id', '=', 'o.bill_id'))
                    ->leftJoin('dining_tables as t', fn ($join) => $join->on('t.restaurant_id', '=', 'o.restaurant_id')->on('t.id', '=', 'o.table_id'))
                    ->where('o.restaurant_id', $restaurant)->where('o.branch_id', $branch['id'])->where('b.simulated', ! $production)
                    ->whereBetween('o.business_date', [$from, $to])->orderBy('o.id')->limit(self::LIMIT)
                    ->get(['o.*', 't.code as table_code'])->map(fn ($o) => [$branch['name'], $o->business_date, $o->day_number, $o->bill_id, $o->status, $o->preparation_status, $o->table_code, $o->collection_token,
                        self::money($o->subtotal_minor), self::money($o->discount_minor), self::money($o->vat_minor), self::money($o->sd_minor), self::money($o->service_minor), self::money($o->total_minor),
                        Carbon::parse($o->created_at, 'UTC')->setTimezone(Period::TZ)->format('Y-m-d H:i')]))->all(),
            ],
            'sales' => [
                ['Business date', 'Gross sales', 'Refunds', 'Net sales'],
                collect($sales->daily($from, $to))->map(fn ($day, $date) => [$date, self::money($day['gross']), self::money($day['refunds']), self::money($day['gross'] - $day['refunds'])])->values()->all(),
            ],
            'items' => [
                ['Item', 'Quantity', 'Complimentary', 'Amount'],
                array_map(fn ($item) => [$item['name'].($item['deleted'] ? ' (deleted item)' : ''), $item['quantity'], $item['comp'], self::money($item['amount'])], $sales->summary($from, $to)['top']),
            ],
            'payments' => [
                ['Branch', 'Time (Dhaka)', 'Kind', 'Method', 'Amount', 'Reference', 'Bill'],
                $branches->flatMap(fn ($branch) => DB::table('pos_payments as p')->join('pos_bills as b', fn ($join) => $join->on('b.restaurant_id', '=', 'p.restaurant_id')->on('b.id', '=', 'p.bill_id'))
                    ->where('p.restaurant_id', $restaurant)->where('p.branch_id', $branch['id'])->where('b.simulated', ! $production)
                    ->where('p.created_at', '>=', Period::window($from, $to, $branch['cutoff'])[0])->where('p.created_at', '<', Period::window($from, $to, $branch['cutoff'])[1])
                    ->orderBy('p.id')->limit(self::LIMIT)->get(['p.*'])->map(fn ($p) => [$branch['name'], Carbon::parse($p->created_at, 'UTC')->setTimezone(Period::TZ)->format('Y-m-d H:i'),
                        $p->kind, $p->method, self::money($p->amount_minor), $p->reference, $p->bill_id]))->all(),
            ],
            'expenses' => [
                ['Branch', 'Date', 'Category', 'Description', 'Amount', 'Paid', 'Unpaid', 'Reference', 'Status'],
                $branches->flatMap(fn ($branch) => DB::table('expenses')->where('restaurant_id', $restaurant)->where('branch_id', $branch['id'])->whereBetween('expense_date', [$from, $to])
                    ->orderBy('expense_date')->orderBy('id')->limit(self::LIMIT)->get()->map(fn ($e) => [$branch['name'], substr($e->expense_date, 0, 10), $e->category, $e->description,
                        self::money($e->amount_minor), self::money($e->paid_minor), self::money($e->amount_minor - $e->paid_minor), $e->reference, $e->status]))->all(),
            ],
            'cash' => [
                ['Branch', 'Business date', 'Status', 'Opening float', 'Counted', 'Expected', 'Variance', 'Handover to', 'Notes'],
                $branches->flatMap(fn ($branch) => DB::table('cash_closings')->where('restaurant_id', $restaurant)->where('branch_id', $branch['id'])->whereBetween('business_date', [$from, $to])
                    ->orderBy('business_date')->get()->map(fn ($c) => [$branch['name'], substr($c->business_date, 0, 10), $c->status, self::money($c->opening_float_minor), self::money($c->counted_minor),
                        $c->expected_minor === null ? null : self::money($c->expected_minor), $c->variance_minor === null ? null : self::money($c->variance_minor), $c->handover_to, $c->notes]))->all(),
            ],
            'waiters' => [
                ['Branch', 'Waiter', 'Table', 'Paid bills', 'Sales'],
                array_map(fn ($row) => [$row['branch'], $row['waiter'], $row['table'], $row['bills'], self::money($row['sales'])], $sales->byWaiterAndTable($from, $to)),
            ],
            'reservations' => [
                ['Branch', 'Date', 'Time', 'Guest', 'Party', 'Table', 'Status', 'Advance', 'Method', 'Used on bill', 'Refunded', 'Kept', 'Still held', 'Reason'],
                $branches->flatMap(fn ($branch) => DB::table('reservations as r')->leftJoin('dining_tables as t', fn ($join) => $join->on('t.restaurant_id', '=', 'r.restaurant_id')->on('t.id', '=', 'r.table_id'))
                    ->leftJoin('reservation_advances as a', 'a.reservation_id', '=', 'r.id')
                    ->where('r.restaurant_id', $restaurant)->where('r.branch_id', $branch['id'])->whereBetween('r.starts_at', [$from.' 00:00:00', $to.' 23:59:59'])
                    ->orderBy('r.starts_at')->limit(self::LIMIT)->get(['r.*', 't.code as table_code', 'a.amount_minor', 'a.method', 'a.applied_minor', 'a.refunded_minor', 'a.forfeited_minor'])
                    ->map(fn ($r) => [$branch['name'], substr($r->starts_at, 0, 10), substr($r->starts_at, 11, 5), $r->name, $r->party_size, $r->table_code, $r->status,
                        $r->amount_minor === null ? null : self::money($r->amount_minor), $r->method, self::money($r->applied_minor), self::money($r->refunded_minor), self::money($r->forfeited_minor),
                        $r->amount_minor === null ? null : self::money($r->amount_minor - $r->applied_minor - $r->refunded_minor - $r->forfeited_minor), $r->status_reason]))->all(),
            ],
            'pnl' => [
                ['Day', 'Sales', 'Refunds', 'Net sales', 'Expenses', 'Transfer loss', 'Profit'],
                array_map(fn ($row) => [$row['period'], self::money($row['sales']), self::money($row['refunds']), self::money($row['net_sales']), self::money($row['expenses']), self::money($row['transfer_loss']), self::money($row['profit'])], $sales->profit($from, $to, 'day')),
            ],
        };
    }

    /** Writes the workbook to a temporary file and returns its path. */
    public static function write(string $type, Sales $sales, Counter $counter, string $from, string $to): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $writer = new Writer;
        $writer->openToFile($path);
        if ($type === 'summary') {
            self::summarySheets($writer, $sales, $from, $to);
            $writer->close();

            return $path;
        }
        [$header, $rows] = self::rows($type, $sales, $counter, $from, $to);
        $writer->getCurrentSheet()->setName(substr(self::TYPES[$type], 0, 31));
        $writer->addRow(Row::fromValues($header));
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValues(['Period', $from.' to '.$to, 'Branches', collect($sales->branches())->pluck('name')->implode(', ')]));
        $writer->close();

        return $path;
    }

    /** One workbook: Summary, Daily sales, Payment methods, Items sold. */
    private static function summarySheets(Writer $writer, Sales $sales, string $from, string $to): void
    {
        $summary = $sales->summary($from, $to);
        $sheet = function (string $name, array $header, iterable $rows, bool $first = false) use ($writer): void {
            $first ? $writer->getCurrentSheet()->setName($name) : $writer->addNewSheetAndMakeItCurrent()->setName($name);
            $writer->addRow(Row::fromValues($header));
            foreach ($rows as $row) {
                $writer->addRow(Row::fromValues($row));
            }
        };
        $sheet('Summary', ['Measure', 'Value'], [
            ['Period', $from.' to '.$to], ['Gross sales', self::money($summary['gross'])], ['Refunds', self::money($summary['refunds'])], ['Net sales', self::money($summary['net'])],
            ['Discounts', self::money($summary['discount'])], ['Orders', $summary['orders']], ['Average order', self::money($summary['average'])], ['Items sold', $summary['items']],
            ['Branches', collect($sales->branches())->pluck('name')->implode(', ')],
        ], true);
        $sheet('Daily sales', ['Business date', 'Gross sales', 'Refunds', 'Net sales'],
            collect($sales->daily($from, $to))->map(fn ($day, $date) => [$date, self::money($day['gross']), self::money($day['refunds']), self::money($day['gross'] - $day['refunds'])])->values()->all());
        $sheet('Payment methods', ['Method', 'Amount'], collect($sales->paymentMix($from, $to))->map(fn ($amount, $method) => [$method, self::money($amount)])->values()->all());
        $sheet('Items sold', ['Item', 'Quantity', 'Complimentary', 'Amount'], array_map(fn ($item) => [$item['name'].($item['deleted'] ? ' (deleted item)' : ''), $item['quantity'], $item['comp'], self::money($item['amount'])], $summary['top']));
    }
}
