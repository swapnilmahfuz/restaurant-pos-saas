<?php

namespace App\Domain\Payroll;

use App\Domain\Pos\Counter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Monthly payroll: preview -> owner approval -> finalisation -> payment, with audited corrections. The owner's policy (day
 * divisor, whether absence and unpaid leave deduct, proration) is stored empty and must be set before any preview (D49).
 * Money rules: advances are expensed once when given; finalisation expenses only the net payable, so nothing is counted twice.
 */
final class Payroll
{
    public static function policy(Counter $counter): ?object
    {
        return DB::table('payroll_policies')->where('restaurant_id', $counter->staff->restaurant_id)->first();
    }

    public static function complete(?object $policy): bool
    {
        return $policy && $policy->divisor_days !== null && $policy->absence_deducts !== null && $policy->unpaid_leave_deducts !== null && $policy->proration !== null;
    }

    private static function guardRecent(Counter $counter): void
    {
        abort_unless($counter->staff->role === 'owner', 403, 'Only the owner sets the payroll policy.');
        abort_if(DB::table('payroll_runs')->where('restaurant_id', $counter->staff->restaurant_id)->whereIn('status', ['approved', 'finalized'])->where('month', '>=', now('Asia/Dhaka')->subMonths(1)->format('Y-m'))->exists(), 409, 'Policy changes are blocked while a recent payroll is approved or finalised.');
    }

    /**
     * Salary rules. One day's pay is the gross divided by 30, or by 30 minus the monthly holidays (the owner chooses); the older
     * form that sends the divisor directly is still accepted.
     */
    public static function savePolicy(Counter $counter, array $input): void
    {
        self::guardRecent($counter);
        $current = Salary::row($counter->staff->restaurant_id);
        $holidays = (int) ($current->monthly_holidays ?? 4);
        $basis = $input['day_basis'] ?? null;
        $divisor = $basis === 'less_holidays' ? 30 - $holidays : (isset($input['divisor_days']) && $basis === null ? (int) $input['divisor_days'] : 30);
        $values = ['divisor_days' => $divisor, 'absence_deducts' => (bool) $input['absence_deducts'], 'unpaid_leave_deducts' => (bool) $input['unpaid_leave_deducts'], 'proration' => $input['proration'], 'updated_by' => $counter->staff->id, 'updated_at' => now()];
        if ($basis !== null) {
            $values['day_basis'] = $basis;
        } elseif (isset($input['divisor_days'])) {
            $values['day_basis'] = $divisor === 30 - $holidays && $divisor !== 30 ? 'less_holidays' : 'days30';
        }
        if (isset($input['encash_holidays'])) {
            $values['encash_holidays'] = (bool) $input['encash_holidays'];
        }
        DB::table('payroll_policies')->updateOrInsert(['restaurant_id' => $counter->staff->restaurant_id], $values + ['created_at' => now()]);
        $counter->audit('payroll.policy_saved', $values);
    }

    /** Holidays a month, default open days and hours. The divisor follows when the day rate uses "30 minus holidays". */
    public static function saveHolidays(Counter $counter, array $input): void
    {
        self::guardRecent($counter);
        $current = Salary::row($counter->staff->restaurant_id);
        $values = ['monthly_holidays' => (int) $input['monthly_holidays'], 'weekly_off' => (int) $input['weekly_off'], 'open_from' => $input['open_from'], 'open_to' => $input['open_to'], 'updated_by' => $counter->staff->id, 'updated_at' => now()];
        if (($current->day_basis ?? 'days30') === 'less_holidays') {
            $values['divisor_days'] = 30 - $values['monthly_holidays'];
        }
        DB::table('payroll_policies')->updateOrInsert(['restaurant_id' => $counter->staff->restaurant_id], $values + ['created_at' => now()]);
        $counter->audit('payroll.holidays_saved', $values);
    }

    public static function saveLeaveTypes(Counter $counter, array $input): void
    {
        abort_unless($counter->staff->role === 'owner', 403, 'Only the owner sets leave types.');
        $values = ['casual_days' => (int) $input['casual_days'], 'sick_days' => (int) $input['sick_days'], 'earned_days' => (int) $input['earned_days'], 'special_days' => (int) $input['special_days'], 'special_name' => trim($input['special_name']), 'special_paid' => (bool) $input['special_paid'], 'updated_by' => $counter->staff->id, 'updated_at' => now()];
        DB::table('payroll_policies')->updateOrInsert(['restaurant_id' => $counter->staff->restaurant_id], $values + ['created_at' => now()]);
        $counter->audit('payroll.leave_types_saved', $values);
    }

    public static function runs(Counter $counter)
    {
        return DB::table('payroll_runs')->where('restaurant_id', $counter->staff->restaurant_id)->orderByDesc('month')->limit(36)->get();
    }

    public static function run(Counter $counter, int|string $id, bool $lock = false): object
    {
        $query = DB::table('payroll_runs')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $id);

        return ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
    }

    public static function lines(Counter $counter, int $run)
    {
        return DB::table('payroll_lines as l')->join('employees as e', fn ($j) => $j->on('e.restaurant_id', '=', 'l.restaurant_id')->on('e.id', '=', 'l.employee_id'))
            ->join('branches as b', fn ($j) => $j->on('b.restaurant_id', '=', 'l.restaurant_id')->on('b.id', '=', 'l.branch_id'))
            ->where('l.restaurant_id', $counter->staff->restaurant_id)->where('l.run_id', $run)->orderBy('e.name')->get(['l.*', 'e.name', 'e.designation', 'e.code', 'b.name as branch']);
    }

    /** Builds (or rebuilds, while still a preview) the payroll lines for a month. */
    public static function preview(Counter $counter, string $month): int
    {
        abort_unless($counter->can('payroll.run'), 403);
        $restaurant = $counter->staff->restaurant_id;
        $policy = self::policy($counter);
        if (! self::complete($policy)) {
            throw ValidationException::withMessages(['month' => 'The owner must set the payroll policy (day divisor, absence, unpaid leave and proration) first.']);
        }
        $first = Carbon::createFromFormat('Y-m-d', $month.'-01', 'Asia/Dhaka')->startOfDay();
        if ($first->gt(Carbon::now('Asia/Dhaka'))) {
            throw ValidationException::withMessages(['month' => 'You cannot prepare payroll for a future month.']);
        }
        $run = DB::table('payroll_runs')->where('restaurant_id', $restaurant)->where('month', $month)->lockForUpdate()->first();
        abort_if($run && $run->status !== 'preview', 409, 'This month is already approved. Use corrections for changes.');
        $snapshot = ['divisor_days' => (int) $policy->divisor_days, 'encash_holidays' => (bool) $policy->encash_holidays, 'monthly_holidays' => (int) $policy->monthly_holidays, 'absence_deducts' => (bool) $policy->absence_deducts, 'unpaid_leave_deducts' => (bool) $policy->unpaid_leave_deducts, 'proration' => $policy->proration];
        if ($run) {
            DB::table('payroll_lines')->where('run_id', $run->id)->delete();
            DB::table('payroll_runs')->where('id', $run->id)->update(['policy' => json_encode($snapshot), 'updated_at' => now()]);
            $id = (int) $run->id;
        } else {
            $id = DB::table('payroll_runs')->insertGetId(['restaurant_id' => $restaurant, 'month' => $month, 'status' => 'preview', 'policy' => json_encode($snapshot), 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now()]);
        }
        $last = $first->copy()->endOfMonth()->startOfDay();
        $days = $first->daysInMonth;
        $holidays = DB::table('holidays')->where('restaurant_id', $restaurant)->whereBetween('holiday_on', [$first->toDateString(), $last->toDateString()])->pluck('holiday_on')->map(fn ($d) => substr($d, 0, 10))->all();
        foreach (DB::table('employees')->where('restaurant_id', $restaurant)->where('joined_on', '<=', $last->toDateString())->where(fn ($q) => $q->whereNull('left_on')->orWhere('left_on', '>=', $first->toDateString()))->orderBy('id')->get() as $e) {
            $from = Carbon::parse(max($e->joined_on, $first->toDateString()), 'Asia/Dhaka');
            $to = Carbon::parse($e->left_on ? min($e->left_on, $last->toDateString()) : $last->toDateString(), 'Asia/Dhaka');
            $active = (int) $from->diffInDays($to) + 1;
            $gross = $snapshot['proration'] === 'calendar' && $active < $days ? self::div($e->salary_minor * $active, $days) : (int) $e->salary_minor;
            $leaves = DB::table('leaves')->where('employee_id', $e->id)->where('status', 'approved')->where('from_on', '<=', $last->toDateString())->where('to_on', '>=', $first->toDateString())->get();
            $attendance = DB::table('attendance')->where('employee_id', $e->id)->whereBetween('work_date', [$first->toDateString(), $last->toDateString()])->pluck('status', 'work_date')->mapWithKeys(fn ($v, $k) => [substr($k, 0, 10) => $v])->all();
            $off = DB::table('roster_entries')->where('employee_id', $e->id)->where('is_off', true)->whereBetween('work_date', [$first->toDateString(), $last->toDateString()])->pluck('work_date')->map(fn ($d) => substr($d, 0, 10))->all();
            $rostered = DB::table('roster_entries')->where('employee_id', $e->id)->where('is_off', false)->whereBetween('work_date', [$first->toDateString(), $last->toDateString()])->pluck('work_date')->map(fn ($d) => substr($d, 0, 10))->all();
            $halves = 0;
            $unpaidLeave = [];
            $absent = [];
            for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
                $date = $d->toDateString();
                if (in_array($date, $holidays, true)) {
                    continue;
                }
                $leave = $leaves->first(fn ($l) => substr($l->from_on, 0, 10) <= $date && substr($l->to_on, 0, 10) >= $date);
                if ($leave) {
                    if ($leave->kind === 'unpaid') {
                        $unpaidLeave[] = $date;
                        $halves += $snapshot['unpaid_leave_deducts'] ? 2 : 0;
                    }

                    continue;
                }
                if (in_array($date, $off, true)) {
                    continue;
                }
                $status = $attendance[$date] ?? null;
                if ($status === 'absent') {
                    $absent[] = $date;
                    $halves += $snapshot['absence_deducts'] ? 2 : 0;
                } elseif ($status === 'half') {
                    $absent[] = $date.' (half)';
                    $halves += $snapshot['absence_deducts'] ? 1 : 0;
                }
            }
            $deduction = min($gross, self::div($e->salary_minor * $halves, 2 * $snapshot['divisor_days']));
            // Holidays the employee did not take are paid at one day's pay when the owner allows encashment (whole months only).
            $takenHolidays = 0;
            foreach (DB::table('leaves')->where('employee_id', $e->id)->where('type', 'holiday')->where('status', 'approved')->where('from_on', '<=', $last->toDateString())->where('to_on', '>=', $first->toDateString())->get(['from_on', 'to_on']) as $h) {
                $takenHolidays += (int) Carbon::parse(max(substr($h->from_on, 0, 10), $first->toDateString()))->diffInDays(Carbon::parse(min(substr($h->to_on, 0, 10), $last->toDateString()))) + 1;
            }
            $unused = max(0, $snapshot['monthly_holidays'] - $takenHolidays);
            $encashment = $snapshot['encash_holidays'] && $active === $days ? self::div($e->salary_minor * $unused, $snapshot['divisor_days']) : 0;
            $room = $gross - $deduction + $encashment;
            $recoveries = [];
            foreach (DB::table('employee_advances')->where('employee_id', $e->id)->whereColumn('recovered_minor', '<', 'amount_minor')->orderBy('id')->get() as $advance) {
                $take = min($advance->amount_minor - $advance->recovered_minor, (int) ceil($advance->amount_minor / $advance->months), $room);
                if ($take > 0) {
                    $recoveries[] = ['advance_id' => (int) $advance->id, 'amount_minor' => $take];
                    $room -= $take;
                }
            }
            $recovery = array_sum(array_column($recoveries, 'amount_minor'));
            DB::table('payroll_lines')->insert([
                'restaurant_id' => $restaurant, 'run_id' => $id, 'employee_id' => $e->id, 'branch_id' => $e->primary_branch_id, 'gross_minor' => $gross, 'deduction_minor' => $deduction, 'recovery_minor' => $recovery, 'encashment_minor' => $encashment,
                'net_minor' => $gross - $deduction + $encashment - $recovery, 'created_at' => now(), 'updated_at' => now(),
                'details' => json_encode(['days_in_month' => $days, 'active_days' => $active, 'salary_minor' => (int) $e->salary_minor, 'deduction_halves' => $halves, 'unused_holidays' => $unused, 'taken_holidays' => $takenHolidays, 'absent' => $absent, 'unpaid_leave' => $unpaidLeave, 'recoveries' => $recoveries,
                    'rostered_without_attendance' => count(array_filter($rostered, fn ($date) => $date <= now('Asia/Dhaka')->toDateString() && ! isset($attendance[$date]) && ! in_array($date, $holidays, true)))], JSON_THROW_ON_ERROR),
            ]);
        }
        $counter->audit('payroll.previewed', ['run_id' => $id, 'month' => $month]);

        return $id;
    }

    /** Whole-minor division rounded half up. */
    private static function div(int $numerator, int $denominator): int
    {
        return intdiv(2 * $numerator + $denominator, 2 * $denominator);
    }

    public static function approve(Counter $counter, int $id): void
    {
        abort_unless($counter->staff->role === 'owner', 403, 'Only the owner approves payroll.');
        $run = self::run($counter, $id, true);
        abort_unless($run->status === 'preview', 409, 'This payroll was already approved.');
        abort_unless(DB::table('payroll_lines')->where('run_id', $id)->exists(), 422, 'There are no employees in this payroll.');
        DB::table('payroll_runs')->where('id', $id)->update(['status' => 'approved', 'approved_by' => $counter->staff->id, 'approved_at' => now(), 'updated_at' => now()]);
        $counter->audit('payroll.approved', ['run_id' => $id, 'month' => $run->month]);
    }

    /** Fixes the run: one Salaries expense per branch for the net payable, and advance recovery is booked. */
    public static function finalize(Counter $counter, int $id): void
    {
        abort_unless($counter->can('payroll.run'), 403);
        $run = self::run($counter, $id, true);
        abort_unless($run->status === 'approved', 409, 'The owner must approve the payroll first.');
        $lines = DB::table('payroll_lines')->where('run_id', $id)->get();
        foreach ($lines->groupBy('branch_id') as $branch => $group) {
            $total = (int) $group->sum('net_minor');
            if ($total <= 0) {
                continue;
            }
            $name = DB::table('branches')->where('id', $branch)->value('name');
            $key = (string) Str::uuid();
            $expense = DB::table('expenses')->insertGetId([
                'restaurant_id' => $run->restaurant_id, 'branch_id' => $branch, 'expense_date' => $run->month.'-'.str_pad((string) Carbon::createFromFormat('Y-m-d', $run->month.'-01')->daysInMonth, 2, '0', STR_PAD_LEFT),
                'category' => 'Salaries', 'description' => "Payroll {$run->month} · {$name}", 'amount_minor' => $total, 'paid_minor' => 0, 'status' => 'active',
                'dedupe_hash' => hash('sha256', 'payroll|'.$id.'|'.$branch), 'request_key' => $key, 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('payroll_expenses')->insert(['restaurant_id' => $run->restaurant_id, 'run_id' => $id, 'branch_id' => $branch, 'expense_id' => $expense]);
            DB::table('expense_events')->insert(['restaurant_id' => $run->restaurant_id, 'branch_id' => $branch, 'expense_id' => $expense, 'staff_id' => $counter->staff->id, 'event' => 'created', 'reason' => 'Payroll '.$run->month, 'created_at' => now()]);
        }
        foreach ($lines as $line) {
            foreach (json_decode($line->details, true)['recoveries'] ?? [] as $recovery) {
                DB::table('employee_advances')->where('id', $recovery['advance_id'])->increment('recovered_minor', $recovery['amount_minor']);
            }
        }
        DB::table('payroll_runs')->where('id', $id)->update(['status' => 'finalized', 'finalized_by' => $counter->staff->id, 'finalized_at' => now(), 'updated_at' => now()]);
        $counter->audit('payroll.finalized', ['run_id' => $id, 'month' => $run->month]);
    }

    /** Pays one employee's outstanding net amount. */
    public static function pay(Counter $counter, int $line, array $input): void
    {
        abort_unless($counter->can('payroll.pay'), 403);
        $row = DB::table('payroll_lines')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $line)->lockForUpdate()->firstOrFail();
        $run = self::run($counter, $row->run_id, true);
        abort_unless($run->status === 'finalized', 409, 'Payroll must be finalised before paying.');
        $due = (int) $row->net_minor - (int) $row->paid_minor;
        abort_unless($due > 0, 409, 'Nothing is owed on this line.');
        $method = $input['method'];
        if (! array_key_exists($method, Counter::METHODS) || ($method !== 'cash' && blank($input['reference'] ?? null))) {
            throw ValidationException::withMessages(['method' => 'Choose a method and add a reference for non-cash payments.']);
        }
        self::expenseFor($row)?->increment('paid_minor', $due);
        DB::table('payroll_lines')->where('id', $line)->update(['paid_minor' => $row->net_minor, 'payment' => 'paid', 'method' => $method, 'reference' => $input['reference'] ?? null, 'paid_by' => $counter->staff->id, 'paid_at' => now(), 'updated_at' => now()]);
        $counter->audit('payroll.paid', ['line_id' => $line, 'employee_id' => $row->employee_id, 'amount_minor' => $due]);
    }

    private static function expenseFor(object $line)
    {
        $expense = DB::table('payroll_expenses')->where('run_id', $line->run_id)->where('branch_id', $line->branch_id)->value('expense_id');

        return $expense ? DB::table('expenses')->where('id', $expense) : null;
    }

    /** Owner-only correction after finalisation: a signed amount with a reason, kept as its own record. */
    public static function adjust(Counter $counter, int $line, int $amount, string $reason): void
    {
        abort_unless($counter->staff->role === 'owner', 403, 'Only the owner corrects finalised payroll.');
        if ($amount === 0 || blank($reason)) {
            throw ValidationException::withMessages(['amount' => 'Enter a non-zero amount and the reason.']);
        }
        $row = DB::table('payroll_lines')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $line)->lockForUpdate()->firstOrFail();
        abort_unless(self::run($counter, $row->run_id, true)->status === 'finalized', 409, 'Only finalised payroll can be corrected.');
        $net = (int) $row->net_minor + $amount;
        if ($net < 0) {
            throw ValidationException::withMessages(['amount' => 'The correction would make the net pay negative.']);
        }
        DB::table('payroll_adjustments')->insert(['restaurant_id' => $row->restaurant_id, 'line_id' => $line, 'amount_minor' => $amount, 'reason' => trim($reason), 'staff_id' => $counter->staff->id, 'created_at' => now()]);
        $expense = self::expenseFor($row);
        if ($expense) {
            $expense->increment('amount_minor', $amount);
        } elseif ($amount > 0) {
            $key = (string) Str::uuid();
            $id = DB::table('expenses')->insertGetId(['restaurant_id' => $row->restaurant_id, 'branch_id' => $row->branch_id, 'expense_date' => now('Asia/Dhaka')->toDateString(), 'category' => 'Salaries', 'description' => 'Payroll correction · line '.$line, 'amount_minor' => $amount, 'paid_minor' => 0, 'status' => 'active', 'dedupe_hash' => hash('sha256', 'payroll|'.$row->run_id.'|'.$row->branch_id), 'request_key' => $key, 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('payroll_expenses')->insert(['restaurant_id' => $row->restaurant_id, 'run_id' => $row->run_id, 'branch_id' => $row->branch_id, 'expense_id' => $id]);
        }
        DB::table('payroll_lines')->where('id', $line)->update(['adjustment_minor' => (int) $row->adjustment_minor + $amount, 'net_minor' => $net, 'payment' => $net > (int) $row->paid_minor ? 'unpaid' : 'paid', 'updated_at' => now()]);
        $counter->audit('payroll.corrected', ['line_id' => $line, 'amount_minor' => $amount, 'reason' => $reason]);
    }
}
