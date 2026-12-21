<?php

namespace App\Http\Controllers;

use App\Domain\Payroll\Hr;
use App\Domain\Payroll\Payroll;
use App\Domain\Payroll\Reports;
use App\Domain\Payroll\Salary;
use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use App\Support\Images;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PayrollController
{
    private function counter(Request $request, string $branch, string $permission = 'payroll.view'): Counter
    {
        $counter = Counter::payroll($request->user('staff'), $branch);
        abort_unless($counter->can($permission), 403);

        return $counter;
    }

    private function go(string $route, string $branch, string $message, array $params = []): RedirectResponse
    {
        return to_route('staff.payroll.'.$route, ['branch' => $branch, ...$params])->with('status', $message);
    }

    public function index(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);

        return view('payroll.index', ['counter' => $counter, 'employees' => Hr::employees($counter), 'branches' => $this->branches($counter), 'unlocked' => Salary::visible($counter)]);
    }

    private function branches(Counter $counter)
    {
        return DB::table('branches')->where('restaurant_id', $counter->staff->restaurant_id)->orderBy('name')->pluck('name', 'id');
    }

    public function employee(Request $request, string $branch, ?string $employee = null): View
    {
        $counter = $this->counter($request, $branch);
        $row = $employee ? Hr::employee($counter, $employee) : null;

        return view('payroll.employee', [
            'counter' => $counter, 'employee' => $row, 'branches' => $this->branches($counter), 'assigned' => $row ? Hr::assignments($row->id) : [(int) $counter->branch->id],
            'logins' => DB::table('staff')->where('restaurant_id', $counter->staff->restaurant_id)->orderBy('name')->get(['id', 'name', 'role']),
            'advances' => $row ? Hr::advances($counter, $row->id) : collect(), 'methods' => Counter::METHODS,
        ]);
    }

    public function saveEmployee(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.employees');
        $input = $request->validate([
            'id' => ['nullable', 'integer', 'min:1'], 'name' => ['required', 'string', 'max:80'], 'phone' => ['nullable', 'string', 'max:25'], 'designation' => ['nullable', 'string', 'max:60'], 'device_user_id' => ['nullable', 'string', 'max:40', 'regex:/\A[A-Za-z0-9_-]+\z/'],
            'joined_on' => ['required', 'date_format:Y-m-d'], 'left_on' => ['nullable', 'date_format:Y-m-d'], 'salary' => ['nullable', 'string', Money::INPUT], 'staff_id' => ['nullable', 'integer', 'min:1'],
            'primary_branch_id' => ['required', 'integer', 'min:1'], 'branches' => ['required', 'array', 'min:1'], 'branches.*' => ['integer', 'min:1'],
            'nid' => ['required', 'string', 'regex:/\A(\d{10}|\d{13}|\d{17})\z/'], 'blood_group' => ['nullable', 'string', 'max:3', Rule::in([...Hr::BLOOD, ...array_map(fn ($b) => str_replace('-', '−', $b), Hr::BLOOD)])],
            'father_name' => ['nullable', 'string', 'max:80'], 'mother_name' => ['nullable', 'string', 'max:80'], 'address' => ['nullable', 'string', 'max:250'],
            'photo' => ['nullable', ...Images::RULES], 'remove_photo' => ['sometimes', 'boolean'],
        ], ['nid.regex' => 'The NID or birth registration number must be 10, 13 or 17 digits.', 'nid.required' => 'The NID or birth registration number is required.']);
        $input['is_active'] = $request->boolean('is_active');
        $photo = $request->file('photo');
        $remove = $request->boolean('remove_photo');
        $id = $counter->locked(function (Counter $locked) use ($input, $photo, $remove) {
            $id = Hr::saveEmployee($locked, $input['id'] ?? null, $input);
            Hr::savePhoto($locked, $id, $photo, $remove);

            return $id;
        });

        return $this->go('employee', $branch, 'Employee saved.', ['employee' => $id]);
    }

    public function roster(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);
        $input = $request->validate(['week' => ['nullable', 'date_format:Y-m-d']]);
        $start = Carbon::parse($input['week'] ?? now('Asia/Dhaka')->toDateString(), 'Asia/Dhaka')->startOfWeek(Carbon::SATURDAY);
        $days = collect(range(0, 6))->map(fn ($i) => $start->copy()->addDays($i));
        $here = Hr::employees($counter, true)->filter(fn ($e) => in_array((int) $counter->branch->id, Hr::assignments($e->id), true))->values();

        return view('payroll.roster', [
            'counter' => $counter, 'days' => $days, 'employees' => $here, 'shifts' => Hr::shifts($counter), 'holidays' => Hr::holidays($counter)->pluck('name', 'holiday_on')->mapWithKeys(fn ($v, $k) => [substr($k, 0, 10) => $v]),
            'entries' => Hr::roster($counter, $days->first()->toDateString(), $days->last()->toDateString())->mapWithKeys(fn ($r) => [$r->employee_id.'|'.substr($r->work_date, 0, 10) => $r]),
            'attendance' => Hr::attendance($counter, $days->first()->toDateString(), $days->last()->toDateString())->mapWithKeys(fn ($a) => [$a->employee_id.'|'.substr($a->work_date, 0, 10) => $a]), 'start' => $start,
        ]);
    }

    public function shift(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.roster');
        $input = $request->validate(['name' => ['required', 'string', 'max:40'], 'starts_at' => ['required', 'date_format:H:i'], 'ends_at' => ['required', 'date_format:H:i']]);
        $counter->locked(fn (Counter $locked) => Hr::saveShift($locked, $input));

        return $this->go('roster', $branch, 'Shift saved.');
    }

    public function setRoster(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.roster');
        $input = $request->validate(['employee_id' => ['required', 'integer', 'min:1'], 'work_date' => ['required', 'date_format:Y-m-d'], 'shift_id' => ['required', 'regex:/\A(off|\d{1,10})\z/']]);
        $off = $input['shift_id'] === 'off';
        $counter->locked(fn (Counter $locked) => Hr::setRoster($locked, (int) $input['employee_id'], $input['work_date'], $off ? null : (int) $input['shift_id'], $off));

        return $this->go('roster', $branch, 'Roster updated.', ['week' => $input['work_date']]);
    }

    public function mark(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.attendance');
        $input = $request->validate(['employee_id' => ['required', 'integer', 'min:1'], 'work_date' => ['required', 'date_format:Y-m-d'], 'status' => ['required', Rule::in(['present', 'absent', 'half'])], 'check_in' => ['nullable', 'date_format:H:i'], 'check_out' => ['nullable', 'date_format:H:i'], 'note' => ['nullable', 'string', 'max:200'], 'reason' => ['nullable', 'string', 'max:250']]);
        $counter->locked(fn (Counter $locked) => Hr::mark($locked, (int) $input['employee_id'], $input['work_date'], $input['status'], $input['check_in'] ?? null, $input['check_out'] ?? null, $input['note'] ?? null, $input['reason'] ?? null));

        if ($request->input('back') === 'attendance') {
            return $this->go('attendance.day', $branch, 'Attendance saved.', ['date' => $input['work_date']]);
        }

        return $this->go('roster', $branch, 'Attendance saved.', ['week' => $input['work_date']]);
    }

    public function holiday(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.employees');
        $input = $request->validate(['holiday_on' => ['required', 'date_format:Y-m-d'], 'name' => ['required', 'string', 'max:80']]);
        $counter->locked(fn (Counter $locked) => Hr::addHoliday($locked, $input['holiday_on'], $input['name']));

        return $this->go('roster', $branch, 'Holiday added.');
    }

    public function leaves(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);

        $employees = Hr::employees($counter, true)->filter(fn ($e) => in_array((int) $counter->branch->id, Hr::assignments($e->id), true))->values();

        return view('payroll.leaves', ['counter' => $counter, 'list' => Hr::leaves($counter), 'employees' => $employees, 'names' => Hr::typeNames($counter), 'quotas' => Hr::quotas($counter), 'balances' => $employees->mapWithKeys(fn ($e) => [$e->id => Hr::balances($counter, $e->id)])]);
    }

    public function requestLeave(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.leave');
        $input = $request->validate(['employee_id' => ['required', 'integer', 'min:1'], 'from_on' => ['required', 'date_format:Y-m-d'], 'to_on' => ['required', 'date_format:Y-m-d'], 'type' => ['nullable', Rule::in(array_keys(Hr::TYPES))], 'kind' => ['nullable', Rule::in(['paid', 'unpaid'])], 'reason' => ['nullable', 'string', 'max:250']]);
        [$paid, $unpaid] = $counter->locked(fn (Counter $locked) => Hr::requestLeave($locked, (int) $input['employee_id'], $input));

        return $this->go('leaves', $branch, 'Recorded: '.$paid.' day(s) inside the allowance'.($unpaid ? ' and '.$unpaid.' day(s) as unpaid (they will be deducted from salary)' : '').'. It needs a decision.');
    }

    public function decideLeave(Request $request, string $branch, string $leave, string $to): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.leave');
        $counter->locked(fn (Counter $locked) => Hr::decideLeave($locked, (int) $leave, $to));

        return $this->go('leaves', $branch, 'Leave updated.');
    }

    public function advance(Request $request, string $branch, string $employee): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.advances');
        $input = $request->validate(['key' => ['required', 'uuid'], 'amount' => ['required', 'string', Money::INPUT], 'months' => ['required', 'integer', 'min:1', 'max:36'], 'method' => ['required', Rule::in(array_keys(Counter::METHODS))], 'reference' => ['nullable', 'string', 'max:120'], 'reason' => ['nullable', 'string', 'max:250']]);
        $counter->locked(fn (Counter $locked) => Hr::giveAdvance($locked, (int) $employee, $input));

        return $this->go('employee', $branch, 'Advance recorded.', ['employee' => $employee]);
    }

    // ------------------------------------------------------------------ payroll

    public function runs(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch, 'payroll.run');

        return view('payroll.runs', ['counter' => $counter, 'runs' => Payroll::runs($counter), 'policy' => Payroll::policy($counter), 'complete' => Payroll::complete(Payroll::policy($counter))]);
    }

    public function savePolicy(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.run');
        $input = $request->validate(['divisor_days' => ['required', 'integer', 'min:20', 'max:31'], 'absence_deducts' => ['required', 'boolean'], 'unpaid_leave_deducts' => ['required', 'boolean'], 'proration' => ['required', Rule::in(['none', 'calendar'])]]);
        $counter->locked(fn (Counter $locked) => Payroll::savePolicy($locked, $input));

        return $this->go('runs', $branch, 'Payroll policy saved.');
    }

    public function preview(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.run');
        $input = $request->validate(['month' => ['required', 'date_format:Y-m']]);
        $id = $counter->locked(fn (Counter $locked) => Payroll::preview($locked, $input['month']));

        return $this->go('run', $branch, 'Preview prepared. Check it, then the owner approves.', ['run' => $id]);
    }

    public function run(Request $request, string $branch, string $run): View
    {
        $counter = $this->counter($request, $branch, 'payroll.run');
        abort_unless(Salary::allowed($counter), 403);
        $row = Payroll::run($counter, $run);

        return view('payroll.run', ['counter' => $counter, 'run' => $row, 'lines' => Payroll::lines($counter, $row->id), 'methods' => Counter::METHODS]);
    }

    public function runStep(Request $request, string $branch, string $run, string $action): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.run');
        $counter->locked(fn (Counter $locked) => $action === 'approve' ? Payroll::approve($locked, (int) $run) : Payroll::finalize($locked, (int) $run));

        return $this->go('run', $branch, $action === 'approve' ? 'Payroll approved. Attendance and leave for the month are now locked.' : 'Payroll finalised. The expense was recorded.', ['run' => $run]);
    }

    public function pay(Request $request, string $branch, string $run, string $line): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.pay');
        $input = $request->validate(['method' => ['required', Rule::in(array_keys(Counter::METHODS))], 'reference' => ['nullable', 'string', 'max:120']]);
        $counter->locked(fn (Counter $locked) => Payroll::pay($locked, (int) $line, $input));

        return $this->go('run', $branch, 'Payment recorded.', ['run' => $run]);
    }

    public function adjust(Request $request, string $branch, string $run, string $line): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.run');
        $input = $request->validate(['amount' => ['required', 'string', 'regex:/\A-?\d{1,9}(\.\d{1,2})?\z/'], 'reason' => ['required', 'string', 'max:250']]);
        $minor = (int) round((float) $input['amount'] * 100);
        $counter->locked(fn (Counter $locked) => Payroll::adjust($locked, (int) $line, $minor, $input['reason']));

        return $this->go('run', $branch, 'Correction recorded.', ['run' => $run]);
    }

    public function payslip(Request $request, string $branch, string $run, string $line): Response
    {
        $counter = $this->counter($request, $branch, 'payroll.export');
        $pdf = Reports::payslip($counter, (int) $line);
        $counter->locked(fn (Counter $locked) => $locked->audit('payroll.payslip', ['line_id' => (int) $line]));

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="payslip-'.$line.'.pdf"']);
    }

    public function payslipMonth(Request $request, string $branch, string $employee, string $month): Response
    {
        $counter = $this->counter($request, $branch, 'payroll.export');
        abort_unless(preg_match('/\A\d{4}-\d{2}\z/', $month) === 1, 404);
        $pdf = Reports::payslipFor($counter, (int) $employee, $month);
        $counter->locked(fn (Counter $locked) => $locked->audit('payroll.payslip', ['employee_id' => (int) $employee, 'month' => $month]));

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="payslip-'.$employee.'-'.$month.'.pdf"']);
    }

    public function payslips(Request $request, string $branch, string $run): Response
    {
        $counter = $this->counter($request, $branch, 'payroll.export');
        $row = Payroll::run($counter, $run);
        $pdf = Reports::payslips($counter, (int) $row->id);
        $counter->locked(fn (Counter $locked) => $locked->audit('payroll.payslips', ['run_id' => (int) $run]));

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="payslips-'.$row->month.'.pdf"']);
    }

    public function export(Request $request, string $branch, string $type): BinaryFileResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.export');
        abort_unless(in_array($type, ['employees', 'attendance', 'advances', 'payroll'], true), 404);
        $input = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $path = Reports::write($counter, $type, $input['month'] ?? null);
        $counter->locked(fn (Counter $locked) => $locked->audit('payroll.exported', ['type' => $type, 'month' => $input['month'] ?? null]));

        return response()->download($path, 'hr-'.$type.'-'.now('Asia/Dhaka')->format('Y-m-d').'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend(true);
    }
}
