<?php

namespace App\Domain\Payroll;

use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use App\Domain\Reports\Expenses;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Employee profiles (independent of POS logins), shifts, roster, holidays, manual attendance with audited corrections, leave
 * and salary advances. Owners and HR see every employee of the restaurant; a manager only sees employees assigned to a branch
 * they work in. Once a month's payroll is approved, that month's attendance and leave are locked.
 */
final class Hr
{
    public static function wide(Counter $counter): bool
    {
        return in_array($counter->staff->role, ['owner', 'hr'], true);
    }

    private static function r(Counter $counter, string $table)
    {
        return DB::table($table)->where('restaurant_id', $counter->staff->restaurant_id);
    }

    public static function employees(Counter $counter, bool $activeOnly = false)
    {
        $query = self::r($counter, 'employees');
        if (! self::wide($counter)) {
            $branches = $counter->staff->activeBranches()->pluck('branches.id');
            $query->whereIn('id', DB::table('employee_branches')->where('restaurant_id', $counter->staff->restaurant_id)->whereIn('branch_id', $branches)->select('employee_id'));
        }

        return $query->when($activeOnly, fn ($q) => $q->where('is_active', true))->orderBy('name')->get()->map(function ($e) use ($counter) {
            if (! $counter->can('payroll.salary')) {
                $e->salary_minor = null;
            }

            return $e;
        });
    }

    public static function employee(Counter $counter, int|string $id): object
    {
        return self::employees($counter)->firstWhere('id', (int) $id) ?? abort(404);
    }

    /** An employee of this branch: assigned here, and visible to the staff member. */
    public static function atBranch(Counter $counter, int|string $id): object
    {
        $employee = self::employee($counter, $id);
        abort_unless(DB::table('employee_branches')->where('employee_id', $employee->id)->where('branch_id', $counter->branch->id)->exists(), 404);

        return $employee;
    }

    public static function assignments(int $employee): array
    {
        return DB::table('employee_branches')->where('employee_id', $employee)->pluck('branch_id')->map(fn ($v) => (int) $v)->all();
    }

    public static function saveEmployee(Counter $counter, ?int $id, array $input): int
    {
        abort_unless($counter->can('payroll.employees'), 403);
        $restaurant = $counter->staff->restaurant_id;
        $branches = array_values(array_unique(array_map('intval', $input['branches'])));
        $valid = DB::table('branches')->where('restaurant_id', $restaurant)->whereIn('id', $branches)->pluck('id')->map(fn ($v) => (int) $v)->all();
        if (count($valid) !== count($branches) || ! in_array((int) $input['primary_branch_id'], $branches, true)) {
            throw ValidationException::withMessages(['branches' => 'Choose branches of this restaurant, including the main branch.']);
        }
        $login = $input['staff_id'] ?? null;
        if ($login && (! DB::table('staff')->where('restaurant_id', $restaurant)->where('id', $login)->exists()
            || DB::table('employees')->where('staff_id', $login)->when($id, fn ($q) => $q->where('id', '!=', $id))->exists())) {
            throw ValidationException::withMessages(['staff_id' => 'Choose a login of this restaurant that is not linked to another employee.']);
        }
        $values = [
            'name' => trim($input['name']), 'phone' => filled($input['phone'] ?? null) ? trim($input['phone']) : null, 'designation' => filled($input['designation'] ?? null) ? trim($input['designation']) : null,
            'joined_on' => $input['joined_on'], 'left_on' => $input['left_on'] ?? null, 'staff_id' => $login ?: null, 'primary_branch_id' => (int) $input['primary_branch_id'],
            'is_active' => (bool) ($input['is_active'] ?? true), 'updated_at' => now(),
            'device_user_id' => filled($input['device_user_id'] ?? null) ? trim($input['device_user_id']) : null,
        ];
        if ($values['device_user_id'] !== null && DB::table('employees')->where('restaurant_id', $restaurant)->where('device_user_id', $values['device_user_id'])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists()) {
            throw ValidationException::withMessages(['device_user_id' => 'That device number belongs to another employee.']);
        }
        if (isset($input['salary']) && $input['salary'] !== '') {
            abort_unless($counter->can('payroll.salary'), 403, 'You are not allowed to set salaries.');
            $values['salary_minor'] = Money::minor($input['salary']);
        } elseif ($id === null) {
            throw ValidationException::withMessages(['salary' => 'Enter the monthly salary (needs permission to set salaries).']);
        }
        if ($values['left_on'] && $values['left_on'] < $values['joined_on']) {
            throw ValidationException::withMessages(['left_on' => 'The leaving date is before the joining date.']);
        }
        if ($id === null) {
            $id = DB::table('employees')->insertGetId(['restaurant_id' => $restaurant, 'created_at' => now()] + $values);
            $counter->audit('employee.created', ['employee_id' => $id]);
        } else {
            $row = self::r($counter, 'employees')->where('id', $id)->lockForUpdate()->firstOrFail();
            self::r($counter, 'employees')->where('id', $id)->update($values);
            $counter->audit('employee.updated', ['employee_id' => $id, 'salary_changed' => isset($values['salary_minor']) && (int) $values['salary_minor'] !== (int) $row->salary_minor, 'previous_salary_minor' => isset($values['salary_minor']) ? (int) $row->salary_minor : null, 'salary_minor' => $values['salary_minor'] ?? null]);
        }
        DB::table('employee_branches')->where('employee_id', $id)->delete();
        DB::table('employee_branches')->insert(array_map(fn ($b) => ['restaurant_id' => $restaurant, 'employee_id' => $id, 'branch_id' => $b], $branches));

        return $id;
    }

    // ------------------------------------------------------------------ shifts, roster, holidays

    public static function shifts(Counter $counter)
    {
        return self::r($counter, 'shifts')->where('is_active', true)->orderBy('starts_at')->get();
    }

    public static function saveShift(Counter $counter, array $input): void
    {
        abort_unless($counter->can('payroll.roster'), 403);
        if (self::r($counter, 'shifts')->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($input['name']))])->exists()) {
            throw ValidationException::withMessages(['name' => 'A shift with this name exists.']);
        }
        DB::table('shifts')->insert(['restaurant_id' => $counter->staff->restaurant_id, 'name' => trim($input['name']), 'starts_at' => $input['starts_at'], 'ends_at' => $input['ends_at'], 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    public static function roster(Counter $counter, string $from, string $to)
    {
        return DB::table('roster_entries as r')->leftJoin('shifts as s', fn ($j) => $j->on('s.restaurant_id', '=', 'r.restaurant_id')->on('s.id', '=', 'r.shift_id'))
            ->where('r.restaurant_id', $counter->staff->restaurant_id)->where('r.branch_id', $counter->branch->id)->whereBetween('r.work_date', [$from, $to])->get(['r.*', 's.name as shift', 's.starts_at', 's.ends_at']);
    }

    /** Sets one day for one employee: a shift, or a weekly off (shift blank). */
    public static function setRoster(Counter $counter, int $employee, string $date, ?int $shift, bool $off): void
    {
        abort_unless($counter->can('payroll.roster'), 403);
        $e = self::atBranch($counter, $employee);
        if (! $off && ! self::r($counter, 'shifts')->where('id', $shift)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['shift_id' => 'Choose a shift or mark a day off.']);
        }
        self::assertOpen($counter, $date);
        $values = ['branch_id' => $counter->branch->id, 'shift_id' => $off ? null : $shift, 'is_off' => $off, 'updated_at' => now()];
        $row = DB::table('roster_entries')->where('employee_id', $e->id)->where('work_date', $date)->first();
        if ($row) {
            DB::table('roster_entries')->where('id', $row->id)->update($values);
        } else {
            DB::table('roster_entries')->insert(['restaurant_id' => $counter->staff->restaurant_id, 'employee_id' => $e->id, 'work_date' => $date, 'created_by' => $counter->staff->id, 'created_at' => now()] + $values);
        }
    }

    public static function holidays(Counter $counter)
    {
        return self::r($counter, 'holidays')->orderByDesc('holiday_on')->limit(100)->get();
    }

    public static function addHoliday(Counter $counter, string $date, string $name): void
    {
        abort_unless($counter->can('payroll.employees'), 403);
        self::assertOpen($counter, $date);
        if (self::r($counter, 'holidays')->where('holiday_on', $date)->exists()) {
            throw ValidationException::withMessages(['holiday_on' => 'That day is already a holiday.']);
        }
        DB::table('holidays')->insert(['restaurant_id' => $counter->staff->restaurant_id, 'holiday_on' => $date, 'name' => trim($name), 'created_at' => now(), 'updated_at' => now()]);
        $counter->audit('holiday.added', ['date' => $date, 'name' => $name]);
    }

    // ------------------------------------------------------------------ attendance

    /** Refuses changes to a month whose payroll has been approved or finalised. */
    public static function assertOpen(Counter $counter, string $date): void
    {
        $locked = self::r($counter, 'payroll_runs')->where('month', substr($date, 0, 7))->whereIn('status', ['approved', 'finalized'])->exists();
        abort_if($locked, 409, 'Payroll for '.substr($date, 0, 7).' is approved. Attendance, leave and roster for that month are locked.');
    }

    public static function attendance(Counter $counter, string $from, string $to)
    {
        return DB::table('attendance')->where('restaurant_id', $counter->staff->restaurant_id)->where('branch_id', $counter->branch->id)->whereBetween('work_date', [$from, $to])->get();
    }

    public static function mark(Counter $counter, int $employee, string $date, string $status, ?string $in, ?string $out, ?string $note, ?string $reason): void
    {
        abort_unless($counter->can('payroll.attendance'), 403);
        $e = self::atBranch($counter, $employee);
        if ($date > Carbon::now('Asia/Dhaka')->toDateString()) {
            throw ValidationException::withMessages(['work_date' => 'You cannot record attendance for a future day.']);
        }
        if ($date < $e->joined_on || ($e->left_on && $date > $e->left_on)) {
            throw ValidationException::withMessages(['work_date' => 'The employee was not employed on that day.']);
        }
        self::assertOpen($counter, $date);
        $row = DB::table('attendance')->where('employee_id', $e->id)->where('work_date', $date)->lockForUpdate()->first();
        if ($row && blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Attendance is already recorded for that day. Write the reason for the correction.']);
        }
        $values = ['branch_id' => $counter->branch->id, 'status' => $status, 'check_in' => $in ?: null, 'check_out' => $out ?: null, 'note' => filled($note) ? trim($note) : null, 'recorded_by' => $counter->staff->id, 'source' => 'manual', 'updated_at' => now()];
        if ($row) {
            DB::table('attendance')->where('id', $row->id)->update($values);
        } else {
            DB::table('attendance')->insert(['restaurant_id' => $counter->staff->restaurant_id, 'employee_id' => $e->id, 'work_date' => $date, 'created_at' => now()] + $values);
        }
        DB::table('attendance_events')->insert([
            'restaurant_id' => $counter->staff->restaurant_id, 'employee_id' => $e->id, 'work_date' => $date, 'before' => $row ? json_encode(['status' => $row->status, 'check_in' => $row->check_in, 'check_out' => $row->check_out, 'note' => $row->note]) : null,
            'after' => json_encode(['status' => $status, 'check_in' => $in, 'check_out' => $out, 'note' => $note]), 'reason' => $reason, 'staff_id' => $counter->staff->id, 'created_at' => now(),
        ]);
        $counter->audit($row ? 'attendance.corrected' : 'attendance.recorded', ['employee_id' => $e->id, 'date' => $date, 'status' => $status]);
    }

    // ------------------------------------------------------------------ leave

    public static function leaves(Counter $counter)
    {
        $visible = self::employees($counter)->pluck('id');

        return DB::table('leaves as l')->join('employees as e', fn ($j) => $j->on('e.restaurant_id', '=', 'l.restaurant_id')->on('e.id', '=', 'l.employee_id'))
            ->where('l.restaurant_id', $counter->staff->restaurant_id)->whereIn('l.employee_id', $visible)->orderByDesc('l.from_on')->limit(100)->get(['l.*', 'e.name']);
    }

    public static function requestLeave(Counter $counter, int $employee, array $input): void
    {
        abort_unless($counter->can('payroll.leave'), 403);
        $e = self::atBranch($counter, $employee);
        if ($input['to_on'] < $input['from_on']) {
            throw ValidationException::withMessages(['to_on' => 'The end date is before the start date.']);
        }
        self::assertOpen($counter, $input['from_on']);
        self::assertOpen($counter, $input['to_on']);
        if (self::r($counter, 'leaves')->where('employee_id', $e->id)->whereIn('status', ['requested', 'approved'])->where('from_on', '<=', $input['to_on'])->where('to_on', '>=', $input['from_on'])->exists()) {
            throw ValidationException::withMessages(['from_on' => 'This overlaps another leave.']);
        }
        $id = DB::table('leaves')->insertGetId(['restaurant_id' => $counter->staff->restaurant_id, 'employee_id' => $e->id, 'from_on' => $input['from_on'], 'to_on' => $input['to_on'], 'kind' => $input['kind'], 'status' => 'requested', 'reason' => $input['reason'] ?? null, 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now()]);
        $counter->audit('leave.requested', ['leave_id' => $id, 'employee_id' => $e->id]);
    }

    public static function decideLeave(Counter $counter, int $id, string $to): void
    {
        abort_unless($counter->can('payroll.leave'), 403);
        $leave = self::r($counter, 'leaves')->where('id', $id)->lockForUpdate()->firstOrFail();
        self::employee($counter, $leave->employee_id);                                                  // must be visible to this staff member
        abort_unless(in_array($to, ['approved', 'rejected', 'cancelled'], true), 404);
        abort_unless($leave->status === 'requested' || ($to === 'cancelled' && $leave->status === 'approved'), 409, 'This leave was already decided.');
        self::assertOpen($counter, $leave->from_on);
        self::assertOpen($counter, $leave->to_on);
        self::r($counter, 'leaves')->where('id', $id)->update(['status' => $to, 'decided_by' => $counter->staff->id, 'decided_at' => now(), 'updated_at' => now()]);
        $counter->audit('leave.'.$to, ['leave_id' => $id]);
    }

    // ------------------------------------------------------------------ advances

    public static function advances(Counter $counter, ?int $employee = null)
    {
        $visible = self::employees($counter)->pluck('id');

        return DB::table('employee_advances as a')->join('employees as e', fn ($j) => $j->on('e.restaurant_id', '=', 'a.restaurant_id')->on('e.id', '=', 'a.employee_id'))
            ->where('a.restaurant_id', $counter->staff->restaurant_id)->whereIn('a.employee_id', $visible)->when($employee, fn ($q) => $q->where('a.employee_id', $employee))
            ->orderByDesc('a.id')->limit(100)->get(['a.*', 'e.name']);
    }

    /** Cash or transfer given to an employee. It is recorded as one Salaries expense now; payroll later recovers it in instalments without a second expense. */
    public static function giveAdvance(Counter $counter, int $employee, array $input): void
    {
        abort_unless($counter->can('payroll.advances'), 403);
        $e = self::atBranch($counter, $employee);
        abort_unless($e->is_active && ! $e->left_on, 409, 'This employee is not active.');
        $key = strtolower($input['key']);
        if (self::r($counter, 'employee_advances')->where('request_key', $key)->exists()) {
            return;
        }
        $amount = Money::minor($input['amount']);
        $method = $input['method'];
        if ($amount < 1 || ! in_array($method, $counter->methods(), true) || ($method !== 'cash' && blank($input['reference'] ?? null))) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount, choose an enabled method and add a reference for non-cash payments.']);
        }
        $expense = Expenses::accrue($counter, $counter->businessDate(), 'Salary advance: '.$e->name, $amount, $key, $input['reference'] ?? null, 'Salaries');
        Expenses::addPayment($counter, $expense, $amount, 'Advance given');
        $id = DB::table('employee_advances')->insertGetId($counter->scope() + [
            'employee_id' => $e->id, 'amount_minor' => $amount, 'months' => (int) $input['months'], 'method' => $method, 'reference' => $input['reference'] ?? null, 'reason' => $input['reason'] ?? null,
            'expense_id' => $expense, 'request_key' => $key, 'given_by' => $counter->staff->id, 'given_at' => now(),
        ]);
        $counter->audit('advance.given', ['advance_id' => $id, 'employee_id' => $e->id, 'amount_minor' => $amount, 'months' => (int) $input['months']]);
    }
}
