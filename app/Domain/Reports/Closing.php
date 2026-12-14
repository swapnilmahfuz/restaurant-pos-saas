<?php

namespace App\Domain\Reports;

use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use App\Domain\Reservations\Bookings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Daily cash closing. Expected cash = opening float + cash payments - cash refunds of the business day. Drafts autosave and stay
 * editable; "Close the day" is explicit and fixes the expected amount and variance. After closing, only the owner can reopen it.
 */
final class Closing
{
    public const DENOMINATIONS = [1000, 500, 200, 100, 50, 20, 10, 5, 2, 1];

    public const CHECKLIST = [
        'bills' => 'All bills are paid or voided',
        'kitchen' => 'Kitchen tickets are cleared',
        'drawer' => 'The cash drawer was counted twice',
        'receipts' => 'Receipts and payment slips are filed',
        'handover' => 'Notes for the next shift are written',
    ];

    public static function find(Counter $counter, string $date): ?object
    {
        return $counter->rows('cash_closings')->where('business_date', $date)->first();
    }

    /** Cash taken in and refunded on the business day, in minor units. */
    public static function cash(Counter $counter, string $date): array
    {
        [$start, $end] = Period::window($date, $date, $counter->branch->business_day_cutoff ?? '00:00');
        $production = $counter->staff->restaurant->tenant_type === 'production';
        $query = fn (string $kind) => (int) DB::table('pos_payments as p')->join('pos_bills as b', fn ($join) => $join->on('b.restaurant_id', '=', 'p.restaurant_id')->on('b.id', '=', 'p.bill_id'))
            ->where('p.restaurant_id', $counter->staff->restaurant_id)->where('p.branch_id', $counter->branch->id)->where('b.simulated', ! $production)
            ->where('p.kind', $kind)->where('p.method', 'cash')->where('p.created_at', '>=', $start)->where('p.created_at', '<', $end)->sum('p.amount_minor');

        // Advances taken or returned in cash are drawer money too, although they are not sales.
        $advances = Bookings::cashMovement($counter, $start, $end);

        $drawer = fn (string $direction) => (int) DB::table('drawer_movements')->where('restaurant_id', $counter->staff->restaurant_id)->where('branch_id', $counter->branch->id)
            ->where('direction', $direction)->where('created_at', '>=', $start)->where('created_at', '<', $end)->sum('amount_minor');

        return ['in' => $query('payment') + $advances['in'], 'refunded' => $query('refund') + $advances['refunded'], 'paid_out' => $drawer('out') - $drawer('in')];
    }

    public static function openBills(Counter $counter): int
    {
        return $counter->rows('pos_bills')->where('status', 'open')->count();
    }

    /** @return array{0:array<string,int>,1:int} counts keyed by note value and the total in minor units */
    private static function count(array $input): array
    {
        $counts = [];
        $total = 0;
        foreach (self::DENOMINATIONS as $value) {
            $count = (int) ($input['denominations'][(string) $value] ?? 0);
            $counts[(string) $value] = $count;
            $total += $count * $value * 100;
        }

        return [$counts, $total];
    }

    public static function save(Counter $counter, string $date, array $input): void
    {
        abort_unless($counter->can('reports.cash'), 403);
        $existing = $counter->rows('cash_closings')->where('business_date', $date)->lockForUpdate()->first();
        abort_if($existing && $existing->status === 'closed', 409, 'This day is closed. The owner can reopen it.');
        abort_if($date > Period::today($counter->branch->business_day_cutoff ?? '00:00'), 422, 'You cannot close a future day.');
        [$counts, $total] = self::count($input);
        $checklist = array_fill_keys(array_keys(self::CHECKLIST), false);
        foreach ($input['checklist'] ?? [] as $key) {
            if (array_key_exists($key, $checklist)) {
                $checklist[$key] = true;
            }
        }
        $values = [
            'opening_float_minor' => Money::minor($input['opening_float'] ?? '0'), 'denominations' => json_encode($counts, JSON_THROW_ON_ERROR),
            'counted_minor' => $total, 'checklist' => json_encode($checklist, JSON_THROW_ON_ERROR),
            'handover_to' => filled($input['handover_to'] ?? null) ? trim($input['handover_to']) : null,
            'notes' => filled($input['notes'] ?? null) ? trim($input['notes']) : null, 'updated_by' => $counter->staff->id, 'updated_at' => now(),
        ];
        if ($existing) {
            $counter->rows('cash_closings')->where('id', $existing->id)->update($values);
        } else {
            DB::table('cash_closings')->insert($counter->scope() + $values + ['business_date' => $date, 'status' => 'draft', 'created_at' => now()]);
        }
    }

    public static function close(Counter $counter, string $date): void
    {
        abort_unless($counter->can('reports.cash'), 403);
        $row = $counter->rows('cash_closings')->where('business_date', $date)->lockForUpdate()->first();
        abort_unless($row, 409, 'Save the count first.');
        abort_unless($row->status === 'draft', 409, 'This day is already closed.');
        if (in_array(false, json_decode($row->checklist, true), true)) {
            throw ValidationException::withMessages(['checklist' => 'Tick every item on the checklist before closing the day.']);
        }
        $cash = self::cash($counter, $date);
        $expected = (int) $row->opening_float_minor + $cash['in'] - $cash['refunded'] - $cash['paid_out'];
        $counter->rows('cash_closings')->where('id', $row->id)->update([
            'status' => 'closed', 'expected_minor' => $expected, 'variance_minor' => (int) $row->counted_minor - $expected,
            'closed_by' => $counter->staff->id, 'closed_at' => now(), 'updated_at' => now(),
        ]);
        $counter->audit('cash.closed', ['date' => $date, 'expected_minor' => $expected, 'counted_minor' => (int) $row->counted_minor, 'variance_minor' => (int) $row->counted_minor - $expected]);
    }

    public static function reopen(Counter $counter, string $date, string $reason): void
    {
        abort_unless($counter->staff->role === 'owner', 403);
        $row = $counter->rows('cash_closings')->where('business_date', $date)->lockForUpdate()->first();
        abort_unless($row && $row->status === 'closed', 409, 'This day is not closed.');
        $counter->rows('cash_closings')->where('id', $row->id)->update([
            'status' => 'draft', 'expected_minor' => null, 'variance_minor' => null, 'closed_by' => null, 'closed_at' => null,
            'reopened_count' => $row->reopened_count + 1, 'updated_by' => $counter->staff->id, 'updated_at' => now(),
        ]);
        $counter->audit('cash.reopened', ['date' => $date, 'reason' => $reason, 'was_expected_minor' => $row->expected_minor, 'was_counted_minor' => $row->counted_minor]);
    }
}
