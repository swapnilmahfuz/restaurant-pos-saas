<?php

namespace App\Domain\Payroll;

use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use App\Domain\Reports\Expenses;
use App\Support\Images;
use Illuminate\Http\UploadedFile;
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
            if (! Salary::visible($counter)) {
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
            'nid' => trim($input['nid']), 'blood_group' => self::blood($input['blood_group'] ?? null), 'father_name' => self::text($input['father_name'] ?? null), 'mother_name' => self::text($input['mother_name'] ?? null), 'address' => self::text($input['address'] ?? null),
            'device_user_id' => filled($input['device_user_id'] ?? null) ? trim($input['device_user_id']) : null,
        ];
        if ($values['device_user_id'] !== null && DB::table('employees')->where('restaurant_id', $restaurant)->where('device_user_id', $values['device_user_id'])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists()) {
            throw ValidationException::withMessages(['device_user_id' => 'That device number belongs to another employee.']);
        }
        if (DB::table('employees')->where('restaurant_id', $restaurant)->where('nid', $values['nid'])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists()) {
            throw ValidationException::withMessages(['nid' => 'Another employee already has this NID or birth registration number.']);
        }
        if (isset($input['salary']) && $input['salary'] !== '') {
            abort_unless(Salary::allowed($counter), 403, 'You are not allowed to set salaries.');
            if (! Salary::visible($counter)) {
                throw ValidationException::withMessages(['salary' => 'Unlock salary with the salary password before setting a salary.']);
            }
            $values['salary_minor'] = Money::minor($input['salary']);
        } elseif ($id === null) {
            throw ValidationException::withMessages(['salary' => 'Enter the gross monthly salary. Unlock salary first if it is hidden.']);
        }
        if ($values['left_on'] && $values['left_on'] < $values['joined_on']) {
            throw ValidationException::withMessages(['left_on' => 'The leaving date is before the joining date.']);
        }
        if ($id === null) {
            $id = DB::table('employees')->insertGetId(['restaurant_id' => $restaurant, 'code' => self::nextCode($restaurant), 'created_at' => now()] + $values);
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

    private static function text(?string $value): ?string
    {
        return filled($value) ? trim($value) : null;
    }

    /** "b−", "B-" and "B+" all become the plain form; anything else is refused by the caller's validation. */
    public static function blood(?string $value): ?string
    {
        return filled($value) ? strtoupper(str_replace(['−', '–'], '-', trim($value))) : null;
    }

    public const BLOOD = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

    /** Three letters of the restaurant, a dash and a running number: AUR-0007. */
    public static function nextCode(int $restaurant): string
    {
        $name = (string) DB::table('restaurants')->where('id', $restaurant)->value('name');
        $prefix = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $name).'XXX', 0, 3));
        $last = DB::table('employees')->where('restaurant_id', $restaurant)->where('code', 'like', $prefix.'-%')->pluck('code')->map(fn ($c) => (int) substr($c, 4))->max() ?? 0;

        return $prefix.'-'.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }

    /** Picture for the ID card: stored as a small JPEG on the private disk. */
    public static function savePhoto(Counter $counter, int $id, ?UploadedFile $file, bool $remove): void
    {
        abort_unless($counter->can('payroll.employees'), 403);
        if (! $file && ! $remove) {
            return;
        }
        $row = self::r($counter, 'employees')->where('id', $id)->firstOrFail();
        self::r($counter, 'employees')->where('id', $id)->update(['photo_path' => $file ? Images::store($file, $counter->staff->restaurant_id, 'employee', 480) : null, 'updated_at' => now()]);
        Images::forget($row->photo_path);
    }

    public static function setActive(Counter $counter, int $id, bool $active): void
    {
        abort_unless($counter->can('payroll.employees'), 403);
        $e = self::employee($counter, $id);
        self::r($counter, 'employees')->where('id', $e->id)->update(['is_active' => $active, 'updated_at' => now()]);
        $counter->audit($active ? 'employee.activated' : 'employee.deactivated', ['employee_id' => $e->id]);
    }

    /** True when payroll, attendance, leave, roster or advances already mention the employee: then the record must stay. */
    public static function hasHistory(int $id): bool
    {
        foreach (['payroll_lines', 'attendance', 'leaves', 'employee_advances', 'roster_entries'] as $table) {
            if (DB::table($table)->where('employee_id', $id)->exists()) {
                return true;
            }
        }

        return false;
    }

    public static function delete(Counter $counter, int $id): void
    {
        abort_unless($counter->can('payroll.employees'), 403);
        $e = self::employee($counter, $id);
        if (self::hasHistory($e->id)) {
            throw ValidationException::withMessages(['employee' => $e->name.' has attendance, leave, advance or salary history, so the record must stay. Deactivate instead.']);
        }
        DB::table('employee_branches')->where('employee_id', $e->id)->delete();
        self::r($counter, 'employees')->where('id', $e->id)->delete();
        Images::forget($e->photo_path);
        $counter->audit('employee.deleted', ['employee_id' => $e->id, 'code' => $e->code]);
    }

    // ------------------------------------------------------------------ bulk upload

    public const TEMPLATE = ['Full name *', 'Designation', 'Gross salary *', 'NID or birth reg. no *', 'Father name', 'Mother name', 'Address', 'Blood group', 'Phone', 'Joining date (YYYY-MM-DD)'];

    /** Checks each row of an uploaded sheet. @param array<int,array<int,string>> $rows  @return array<int,array{row:array<int,string>,errors:array<int,string>}> */
    public static function bulkCheck(Counter $counter, array $rows): array
    {
        $seen = DB::table('employees')->where('restaurant_id', $counter->staff->restaurant_id)->pluck('nid')->filter()->flip()->all();
        $checked = [];
        foreach ($rows as $row) {
            $row = array_pad(array_map(fn ($v) => trim((string) $v), $row), count(self::TEMPLATE), '');
            $errors = [];
            if ($row[0] === '' || mb_strlen($row[0]) > 80) {
                $errors[] = 'Name missing or too long';
            }
            if ($row[3] === '') {
                $errors[] = 'NID missing';
            } elseif (! preg_match('/\A(\d{10}|\d{13}|\d{17})\z/', $row[3])) {
                $errors[] = 'NID must be 10, 13 or 17 digits';
            } elseif (isset($seen[$row[3]])) {
                $errors[] = 'NID already exists';
            } else {
                $seen[$row[3]] = true;
            }
            if (! preg_match(Money::INPUT_PATTERN, $row[2]) || Money::minor($row[2]) < 1) {
                $errors[] = 'Gross salary missing or not a number';
            }
            if ($row[7] !== '' && ! in_array(self::blood($row[7]), self::BLOOD, true)) {
                $errors[] = 'Blood group not valid';
            }
            if ($row[9] !== '' && (! preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $row[9]) || ! checkdate((int) substr($row[9], 5, 2), (int) substr($row[9], 8, 2), (int) substr($row[9], 0, 4)))) {
                $errors[] = 'Joining date must be YYYY-MM-DD';
            }
            foreach ([1 => 60, 4 => 80, 5 => 80, 6 => 250, 8 => 25] as $i => $max) {
                if (mb_strlen($row[$i]) > $max) {
                    $errors[] = 'A text is too long';
                    break;
                }
            }
            $checked[] = ['row' => $row, 'errors' => $errors];
        }

        return $checked;
    }

    /** Adds every row that passed the check, to this branch. Run again against the live data inside the transaction. */
    public static function bulkImport(Counter $counter, array $rows): int
    {
        abort_unless($counter->can('payroll.employees') && Salary::visible($counter), 403, 'Unlock salary first.');
        $count = 0;
        foreach (self::bulkCheck($counter, $rows) as $item) {
            if ($item['errors']) {
                continue;
            }
            $r = $item['row'];
            $id = DB::table('employees')->insertGetId([
                'restaurant_id' => $counter->staff->restaurant_id, 'code' => self::nextCode($counter->staff->restaurant_id), 'name' => $r[0], 'designation' => self::text($r[1]), 'salary_minor' => Money::minor($r[2]), 'nid' => $r[3],
                'father_name' => self::text($r[4]), 'mother_name' => self::text($r[5]), 'address' => self::text($r[6]), 'blood_group' => self::blood($r[7]), 'phone' => self::text($r[8]),
                'joined_on' => $r[9] !== '' ? $r[9] : $counter->businessDate(), 'primary_branch_id' => $counter->branch->id, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('employee_branches')->insert(['restaurant_id' => $counter->staff->restaurant_id, 'employee_id' => $id, 'branch_id' => $counter->branch->id]);
            $count++;
        }
        $counter->audit('employee.bulk_imported', ['count' => $count]);

        return $count;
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
        // Present without a time means the person came at the start time (shift start, or the default opening time).
        $in = $status === 'absent' ? null : ($in ?: Attendance::startTime($counter, $e->id, $date));
        $out = $status === 'absent' ? null : $out;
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

    public const TYPES = ['casual' => 'Casual leave', 'sick' => 'Sick leave', 'earned' => 'Earned leave', 'special' => 'Special leave', 'holiday' => 'Weekly holiday'];

    /** What the owner allows: days a year for each leave type, and holidays a month. */
    public static function quotas(Counter $counter): array
    {
        $p = Salary::row($counter->staff->restaurant_id);

        return ['casual' => (int) ($p->casual_days ?? 10), 'sick' => (int) ($p->sick_days ?? 14), 'earned' => (int) ($p->earned_days ?? 12), 'special' => (int) ($p->special_days ?? 5), 'holiday' => (int) ($p->monthly_holidays ?? 4)];
    }

    public static function typeNames(Counter $counter): array
    {
        $names = self::TYPES;
        $special = Salary::row($counter->staff->restaurant_id)->special_name ?? null;
        if (filled($special)) {
            $names['special'] = $special;
        }

        return $names;
    }

    private static function days(string $from, string $to): int
    {
        return (int) Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1;
    }

    /** Days already taken (requested or approved) of one type in the year (month for holidays) around a date. */
    public static function taken(int $employee, string $type, string $date): int
    {
        $holiday = $type === 'holiday';
        $start = $holiday ? substr($date, 0, 7).'-01' : substr($date, 0, 4).'-01-01';
        $end = $holiday ? Carbon::parse($start)->endOfMonth()->toDateString() : substr($date, 0, 4).'-12-31';
        $days = 0;
        foreach (DB::table('leaves')->where('employee_id', $employee)->where('type', $type)->whereIn('status', ['requested', 'approved'])->where('from_on', '<=', $end)->where('to_on', '>=', $start)->get(['from_on', 'to_on']) as $l) {
            $days += self::days(max(substr($l->from_on, 0, 10), $start), min(substr($l->to_on, 0, 10), $end));
        }

        return $days;
    }

    /** @return array<string,array{quota:int,used:int,left:int}> */
    public static function balances(Counter $counter, int $employee, ?string $date = null): array
    {
        $date ??= $counter->businessDate();
        $out = [];
        foreach (self::quotas($counter) as $type => $quota) {
            $used = self::taken($employee, $type, $date);
            $out[$type] = ['quota' => $quota, 'used' => $used, 'left' => max(0, $quota - $used)];
        }

        return $out;
    }

    /**
     * Records leave or a holiday for an employee. Days inside the owner's allowance are paid; days over it become a second,
     * unpaid record (the owner can also mark them absent), so the salary sheet deducts them. Returns [paid days, unpaid days].
     *
     * @return array{0:int,1:int}
     */
    public static function requestLeave(Counter $counter, int $employee, array $input): array
    {
        abort_unless($counter->can('payroll.leave'), 403);
        $e = self::atBranch($counter, $employee);
        $type = $input['type'] ?? 'casual';
        abort_unless(array_key_exists($type, self::TYPES), 422);
        if ($input['to_on'] < $input['from_on']) {
            throw ValidationException::withMessages(['to_on' => 'The end date is before the start date.']);
        }
        if (($type === 'holiday' && substr($input['from_on'], 0, 7) !== substr($input['to_on'], 0, 7)) || ($type !== 'holiday' && substr($input['from_on'], 0, 4) !== substr($input['to_on'], 0, 4))) {
            throw ValidationException::withMessages(['to_on' => $type === 'holiday' ? 'A holiday request must stay inside one month.' : 'A leave request must stay inside one year.']);
        }
        self::assertOpen($counter, $input['from_on']);
        self::assertOpen($counter, $input['to_on']);
        if (self::r($counter, 'leaves')->where('employee_id', $e->id)->whereIn('status', ['requested', 'approved'])->where('from_on', '<=', $input['to_on'])->where('to_on', '>=', $input['from_on'])->exists()) {
            throw ValidationException::withMessages(['from_on' => 'This overlaps another leave.']);
        }
        $policy = Salary::row($counter->staff->restaurant_id);
        $total = self::days($input['from_on'], $input['to_on']);
        $paidType = ! ($type === 'special' && $policy && ! $policy->special_paid);
        $covered = ($input['kind'] ?? null) === 'unpaid' || ! $paidType ? 0 : min($total, self::balances($counter, $e->id, $input['from_on'])[$type]['left']);
        $parts = [];
        if ($covered > 0) {
            $parts[] = ['paid', $input['from_on'], Carbon::parse($input['from_on'])->addDays($covered - 1)->toDateString()];
        }
        if ($covered < $total) {
            $parts[] = ['unpaid', Carbon::parse($input['from_on'])->addDays($covered)->toDateString(), $input['to_on']];
        }
        foreach ($parts as [$kind, $from, $to]) {
            $reason = $input['reason'] ?? null;
            if ($kind === 'unpaid' && $covered < $total && ($input['kind'] ?? null) !== 'unpaid' && $paidType) {
                $reason = trim(($reason ?? '').' (over the allowance)');
            }
            $id = DB::table('leaves')->insertGetId(['restaurant_id' => $counter->staff->restaurant_id, 'employee_id' => $e->id, 'from_on' => $from, 'to_on' => $to, 'kind' => $kind, 'type' => $type, 'status' => 'requested', 'reason' => $reason, 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now()]);
            $counter->audit('leave.requested', ['leave_id' => $id, 'employee_id' => $e->id, 'type' => $type, 'kind' => $kind]);
        }

        return [$covered, $total - $covered];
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
        Expenses::addPayment($counter, $expense, $amount, 'Advance given', $method);
        $id = DB::table('employee_advances')->insertGetId($counter->scope() + [
            'employee_id' => $e->id, 'amount_minor' => $amount, 'months' => (int) $input['months'], 'method' => $method, 'reference' => $input['reference'] ?? null, 'reason' => $input['reason'] ?? null,
            'expense_id' => $expense, 'request_key' => $key, 'given_by' => $counter->staff->id, 'given_at' => now(),
        ]);
        $counter->audit('advance.given', ['advance_id' => $id, 'employee_id' => $e->id, 'amount_minor' => $amount, 'months' => (int) $input['months']]);
    }
}
