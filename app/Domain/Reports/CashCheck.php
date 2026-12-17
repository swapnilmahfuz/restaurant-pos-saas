<?php

namespace App\Domain\Reports;

use App\Domain\Pos\Counter;
use App\Domain\Reservations\Bookings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Cash Checking and the Daily Report (Rimjhim rules, owner-approved).
 *
 *   expected = starting + net sales (+ cash advances) - cash expenses paid - Bank POS - bKash - Other Payments - Savings
 *   difference = counted - expected
 *
 * Starting cash, Bank POS, bKash, Other Payments and Savings are typed by hand and never filled from payment records (default 0; the
 * starting cash is suggested from the previous count). Sales and expenses come from the server and are never typed. A branch either
 * checks the whole business day or, when the owner turns shifts on, each shift on its own. Money is integer minor units.
 */
final class CashCheck
{
    public const DENOMINATIONS = [1000, 500, 200, 100, 50, 20, 10, 5, 2, 1];

    public const MANUAL = ['starting', 'bank', 'bkash', 'other', 'savings', 'others'];

    /** @return list<array{order:int,name:string,start:string,end:string}> the branch's shifts, or none when it checks the whole day */
    public static function shifts(Counter $counter): array
    {
        if (! $counter->branch->shifts_enabled) {
            return [];
        }
        $list = [];
        foreach (array_values((array) $counter->branch->shifts) as $index => $shift) {
            $list[] = ['order' => $index + 1, 'name' => (string) $shift['name'], 'start' => (string) $shift['start'], 'end' => (string) $shift['end']];
        }

        return $list;
    }

    /** Checks the owner's shift settings: names, HH:MM times, in order, inside one business day, never overlapping. */
    public static function validShifts(array $names, array $starts, array $ends, string $cutoff): array
    {
        $out = [];
        $last = -1;
        foreach ($names as $index => $name) {
            $name = trim((string) $name);
            if ($name === '' && ($starts[$index] ?? '') === '' && ($ends[$index] ?? '') === '') {
                continue;
            }
            $start = (string) ($starts[$index] ?? '');
            $end = (string) ($ends[$index] ?? '');
            if ($name === '' || ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start) || ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end)) {
                throw ValidationException::withMessages(['shift_name' => 'Each shift needs a name, a start time and an end time.']);
            }
            [$from, $to] = [self::offset($start, $cutoff), self::offset($end, $cutoff, true)];
            if ($to <= $from || $from < $last) {
                throw ValidationException::withMessages(['shift_name' => 'Shifts must be in order, must not overlap, and must end after they start inside one business day.']);
            }
            $last = $to;
            $out[] = ['name' => mb_substr($name, 0, 40), 'start' => $start, 'end' => $end];
        }
        if (count($out) < 2 || count($out) > 4) {
            throw ValidationException::withMessages(['shift_name' => 'Use between two and four shifts, or turn shifts off.']);
        }

        return $out;
    }

    /** Minutes after the business-day start. An end time equal to the cut-off means the end of the business day. */
    private static function offset(string $time, string $cutoff, bool $end = false): int
    {
        [$h, $m] = array_map('intval', explode(':', $time));
        [$ch, $cm] = array_map('intval', explode(':', $cutoff));
        $minutes = (($h * 60 + $m) - ($ch * 60 + $cm) + 1440) % 1440;

        return $end && $minutes === 0 ? 1440 : $minutes;
    }

    /** UTC [from, to) of the business day, or of one shift of it. */
    public static function window(Counter $counter, string $date, int $order = 0): array
    {
        $cutoff = $counter->branch->business_day_cutoff ?? '00:00';
        [$start, $end] = Period::window($date, $date, $cutoff);
        if ($order === 0) {
            return [$start, $end];
        }
        $shift = collect(self::shifts($counter))->firstWhere('order', $order);
        abort_if($shift === null, 404);
        $base = Carbon::parse($start, 'UTC');

        return [$base->copy()->addMinutes(self::offset($shift['start'], $cutoff))->format('Y-m-d H:i:s'), $base->copy()->addMinutes(self::offset($shift['end'], $cutoff, true))->format('Y-m-d H:i:s')];
    }

    public static function find(Counter $counter, string $date, int $order): ?object
    {
        return $counter->rows('daily_cash_checks')->where('business_date', $date)->where('shift_order', $order)->first();
    }

    /** Net money received in the window (all methods, after refunds paid in it), the cash expenses paid, and cash advances. */
    public static function figures(Counter $counter, string $date, int $order): array
    {
        [$start, $end] = self::window($counter, $date, $order);
        $production = $counter->staff->restaurant->tenant_type === 'production';
        $byMethod = DB::table('pos_payments as p')->join('pos_bills as b', fn ($join) => $join->on('b.restaurant_id', '=', 'p.restaurant_id')->on('b.id', '=', 'p.bill_id'))
            ->where('p.restaurant_id', $counter->staff->restaurant_id)->where('p.branch_id', $counter->branch->id)->where('b.simulated', ! $production)
            ->where('p.created_at', '>=', $start)->where('p.created_at', '<', $end)->selectRaw('p.kind, p.method, SUM(p.amount_minor) as total')->groupBy('p.kind', 'p.method')->get();
        $received = (int) $byMethod->where('kind', 'payment')->sum('total');
        $refunded = (int) $byMethod->where('kind', 'refund')->sum('total');
        $net = fn (array $methods) => (int) $byMethod->where('kind', 'payment')->whereIn('method', $methods)->sum('total') - (int) $byMethod->where('kind', 'refund')->whereIn('method', $methods)->sum('total');
        // only shown as a reminder beside the typed fields; never used in the sum
        $hints = ['bank' => $net(['card']), 'bkash' => $net(['bkash', 'nagad']), 'other' => $net(['other'])];

        $rows = DB::table('drawer_movements as m')->join('expenses as e', fn ($join) => $join->on('e.restaurant_id', '=', 'm.restaurant_id')->on('e.branch_id', '=', 'm.branch_id')->on('e.id', '=', 'm.expense_id'))
            ->where('m.restaurant_id', $counter->staff->restaurant_id)->where('m.branch_id', $counter->branch->id)->where('m.created_at', '>=', $start)->where('m.created_at', '<', $end)
            ->selectRaw("m.expense_id, e.description, e.expense_date, SUM(CASE WHEN m.direction = 'out' THEN m.amount_minor ELSE -m.amount_minor END) as net")
            ->groupBy('m.expense_id', 'e.description', 'e.expense_date')->having('net', '<>', 0)->orderBy('e.description')->get();
        $expenses = $rows->map(fn ($row) => ['name' => (string) $row->description, 'type' => substr((string) $row->expense_date, 0, 10) === $date ? "Today's Expense" : 'Previous Unpaid', 'amount' => (int) $row->net])->all();

        $advance = Bookings::cashMovement($counter, $start, $end);

        return ['sales' => $received - $refunded, 'received' => $received, 'refunded' => $refunded, 'hints' => $hints, 'expenses' => $expenses, 'paid' => array_sum(array_column($expenses, 'amount')), 'advance' => $advance['in'] - $advance['refunded']];
    }

    /** The counted cash of the last saved check before this one: the suggestion for the next starting cash. */
    public static function previousClosing(Counter $counter, string $date, int $order): int
    {
        $row = $counter->rows('daily_cash_checks')->where(fn ($q) => $q->where('business_date', '<', $date)->orWhere(fn ($q2) => $q2->where('business_date', $date)->where('shift_order', '<', $order)))
            ->orderByDesc('business_date')->orderByDesc('shift_order')->first();

        return $row ? self::actual($row) : 0;
    }

    public static function actual(object|array $row): int
    {
        $row = (array) $row;
        $counts = is_array($row['counts']) ? $row['counts'] : json_decode((string) $row['counts'], true, 512, JSON_THROW_ON_ERROR);
        $sum = (int) $row['others_minor'];
        foreach (self::DENOMINATIONS as $value) {
            $sum += $value * 100 * max(0, (int) ($counts[(string) $value] ?? 0));
        }

        return $sum;
    }

    public static function counted(object|array|null $row): bool
    {
        if ($row === null) {
            return false;
        }
        $row = (array) $row;
        $counts = is_array($row['counts']) ? $row['counts'] : json_decode((string) $row['counts'], true, 512, JSON_THROW_ON_ERROR);

        return (int) $row['others_minor'] > 0 || array_sum(array_map('intval', $counts)) > 0;
    }

    /** The whole picture for one day or shift: saved entries (or empty), live server figures, and the result. A closed check shows its fixed snapshot. */
    public static function report(Counter $counter, string $date, int $order): array
    {
        $row = self::find($counter, $date, $order);
        if ($row && $row->status === 'closed' && $row->snapshot) {
            $fixed = json_decode($row->snapshot, true, 512, JSON_THROW_ON_ERROR);

            return $fixed + ['saved' => true, 'closed' => true, 'revision' => (int) $row->revision, 'order' => $order, 'name' => $row->shift_name, 'explanation' => $row->explanation, 'closed_at' => $row->closed_at];
        }
        $manual = array_fill_keys(self::MANUAL, 0);
        $counts = array_fill_keys(self::DENOMINATIONS, 0);
        $previous = self::previousClosing($counter, $date, $order);
        $manual['starting'] = $previous;
        if ($row) {
            foreach (self::MANUAL as $key) {
                $manual[$key] = (int) $row->{$key.'_minor'};
            }
            $counts = array_replace($counts, array_map('intval', json_decode($row->counts, true, 512, JSON_THROW_ON_ERROR)));
        }
        $figures = self::figures($counter, $date, $order);
        $actual = self::actual(['counts' => $counts, 'others_minor' => $manual['others']]);
        $expected = $manual['starting'] + $figures['sales'] + $figures['advance'] - $figures['paid'] - $manual['bank'] - $manual['bkash'] - $manual['other'] - $manual['savings'];
        $tolerance = (int) $counter->branch->cash_tolerance_minor;
        $counted = $row && self::counted($row);
        $difference = $counted ? $actual - $expected : null;
        $name = $order === 0 ? null : collect(self::shifts($counter))->firstWhere('order', $order)['name'] ?? null;

        return [
            'date' => $date, 'order' => $order, 'name' => $name, 'saved' => $row !== null, 'closed' => false, 'revision' => (int) ($row->revision ?? 0), 'manual' => $manual, 'counts' => $counts,
            'previous' => $previous, 'sales' => $figures['sales'], 'received' => $figures['received'], 'refunded' => $figures['refunded'], 'hints' => $figures['hints'], 'advance' => $figures['advance'], 'expenses' => $figures['expenses'], 'paid' => $figures['paid'],
            'expected' => $expected, 'actual' => $actual, 'counted' => $counted, 'difference' => $difference, 'tolerance' => $tolerance, 'band' => self::band($difference, $tolerance), 'explanation' => $row->explanation ?? null,
            'op' => (string) Str::uuid(), 'closed_at' => null,
        ];
    }

    /** Money for screens and the report: 1,234.50 with the taka sign, and a minus sign when negative. */
    public static function taka(int $minor): string
    {
        return ($minor < 0 ? '-' : '').'৳'.number_format(abs($minor) / 100, 2);
    }

    public static function band(?int $difference, int $tolerance): string
    {
        return match (true) {
            $difference === null => 'unknown',
            $difference === 0 => 'matched',
            abs($difference) <= $tolerance => 'tolerance',
            default => 'mismatch',
        };
    }

    /** Saves the typed entries. Stale pages (another save in between) and closed checks are refused; the same key twice saves once. */
    public static function save(Counter $counter, string $date, int $order, array $input): void
    {
        self::assertDate($counter, $date, $order);
        $manual = [];
        foreach (self::MANUAL as $key) {
            $manual[$key.'_minor'] = self::amount($input[$key] ?? '0', $key);
        }
        $counts = [];
        foreach (self::DENOMINATIONS as $value) {
            $counts[(string) $value] = max(0, (int) ($input['counts'][$value] ?? 0));
        }
        $existing = DB::table('daily_cash_checks')->where($counter->scope())->where('business_date', $date)->where('shift_order', $order)->lockForUpdate()->first();
        if ($existing && $existing->last_op === $input['op']) {
            return;
        }
        abort_if($existing && $existing->status === 'closed', 409, 'This check is closed. The owner can reopen it with a reason.');
        abort_if((int) ($existing->revision ?? 0) !== (int) $input['revision'], 409, 'This was saved elsewhere meanwhile. Reload the page and check the figures before saving.');
        $row = $manual + [
            'counts' => json_encode($counts, JSON_THROW_ON_ERROR), 'explanation' => filled($input['explanation'] ?? null) ? trim($input['explanation']) : null,
            'last_op' => $input['op'], 'updated_by' => $counter->staff->id, 'updated_at' => now(),
        ];
        if ($existing) {
            DB::table('daily_cash_checks')->where('id', $existing->id)->update($row + ['revision' => $existing->revision + 1]);
        } else {
            DB::table('daily_cash_checks')->insert($counter->scope() + $row + ['business_date' => $date, 'shift_order' => $order, 'shift_name' => $order === 0 ? null : collect(self::shifts($counter))->firstWhere('order', $order)['name'], 'revision' => 1, 'status' => 'draft', 'created_at' => now()]);
        }
        $counter->audit('cash.saved', ['date' => $date, 'shift' => $order]);
    }

    public static function close(Counter $counter, string $date, int $order): void
    {
        self::assertDate($counter, $date, $order);
        $row = DB::table('daily_cash_checks')->where($counter->scope())->where('business_date', $date)->where('shift_order', $order)->lockForUpdate()->first();
        if ($row === null) {
            throw ValidationException::withMessages(['counts' => 'Save the cash check first.']);
        }
        abort_if($row->status === 'closed', 409, 'This check is already closed.');
        $report = self::report($counter, $date, $order);
        if (! $report['counted']) {
            throw ValidationException::withMessages(['counts' => 'Count the drawer first. A missing count is not the same as zero.']);
        }
        if ($report['band'] === 'mismatch' && ! filled($row->explanation)) {
            throw ValidationException::withMessages(['explanation' => 'Write why the drawer is short or over before closing.']);
        }
        $fixed = array_diff_key($report, array_flip(['op', 'closed', 'closed_at', 'revision', 'saved', 'explanation']));
        DB::table('daily_cash_checks')->where('id', $row->id)->update(['status' => 'closed', 'snapshot' => json_encode($fixed, JSON_THROW_ON_ERROR), 'closed_by' => $counter->staff->id, 'closed_at' => now(), 'revision' => $row->revision + 1, 'updated_at' => now()]);
        $counter->audit('cash.closed', ['date' => $date, 'shift' => $order, 'expected_minor' => $report['expected'], 'actual_minor' => $report['actual'], 'difference_minor' => $report['difference']]);
    }

    public static function reopen(Counter $counter, string $date, int $order, string $reason): void
    {
        abort_unless($counter->staff->role === 'owner', 403);
        $row = DB::table('daily_cash_checks')->where($counter->scope())->where('business_date', $date)->where('shift_order', $order)->lockForUpdate()->first();
        abort_if($row === null || $row->status !== 'closed', 409, 'Only a closed check can be reopened.');
        DB::table('daily_cash_checks')->where('id', $row->id)->update(['status' => 'draft', 'snapshot' => null, 'closed_by' => null, 'closed_at' => null, 'reopened_count' => $row->reopened_count + 1, 'revision' => $row->revision + 1, 'last_op' => null, 'updated_by' => $counter->staff->id, 'updated_at' => now()]);
        $counter->audit('cash.reopened', ['date' => $date, 'shift' => $order, 'reason' => $reason]);
    }

    /** True when any cash check of the date is closed: its expenses are then locked. */
    public static function dayClosed(Counter $counter, string $date): bool
    {
        return $counter->rows('daily_cash_checks')->where('business_date', $date)->where('status', 'closed')->exists();
    }

    private static function assertDate(Counter $counter, string $date, int $order): void
    {
        abort_if($date > Period::today($counter->branch->business_day_cutoff ?? '00:00'), 422, 'You cannot check a future day.');
        $shifts = self::shifts($counter);
        abort_unless($shifts === [] ? $order === 0 : collect($shifts)->contains('order', $order), 422, 'Choose a shift of this branch, or the whole day when shifts are off.');
    }

    private static function amount(mixed $value, string $field): int
    {
        $value = trim((string) $value);
        if ($value === '') {
            return 0;
        }
        if (! preg_match('/^\d{1,9}(\.\d{1,2})?$/', $value)) {
            throw ValidationException::withMessages([$field => 'Use zero or a positive amount with up to two decimals.']);
        }
        [$whole, $part] = array_pad(explode('.', $value), 2, '');

        return (int) $whole * 100 + (int) str_pad($part, 2, '0');
    }
}
