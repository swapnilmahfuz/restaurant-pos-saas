<?php

namespace App\Http\Controllers;

use App\Domain\Payroll\Attendance;
use App\Domain\Payroll\EmployeeIdCard;
use App\Domain\Payroll\Hr;
use App\Domain\Payroll\Payroll;
use App\Domain\Payroll\Salary;
use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use App\Support\Images;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** HR extras: the salary password and lock, the owner's HR settings, employee status and ID card, bulk upload and advances. */
class HrAdminController
{
    private const SECTIONS = ['holidays', 'leave', 'salary', 'privacy'];

    private function counter(Request $request, string $branch, string $permission = 'payroll.view'): Counter
    {
        $counter = Counter::payroll($request->user('staff'), $branch);
        abort_unless($counter->can($permission), 403);

        return $counter;
    }

    private function owner(Request $request, string $branch): Counter
    {
        $counter = $this->counter($request, $branch);
        abort_unless($counter->staff->role === 'owner', 403, 'Only the owner opens HR settings.');

        return $counter;
    }

    private function go(string $route, string $branch, string $message, array $params = []): RedirectResponse
    {
        return to_route('staff.payroll.'.$route, ['branch' => $branch, ...$params])->with('status', $message);
    }

    // ------------------------------------------------------------------ salary lock

    public function lock(Request $request, string $branch): View|RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        abort_unless(Salary::allowed($counter), 403, 'You are not allowed to see salary.');

        return view('payroll.lock', ['counter' => $counter, 'isSet' => Salary::isSet($counter->staff->restaurant_id), 'open' => Salary::open($counter)]);
    }

    public function unlock(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $input = $request->validate(['password' => ['required', 'string', 'max:200']]);
        Salary::unlock($counter, $input['password']);                 // outside a transaction: failed tries must be kept

        return redirect()->to($request->session()->pull('hr_intended', route('staff.payroll.index', $branch)))->with('status', 'Salary unlocked. It locks again after '.Salary::minutes($counter->staff->restaurant_id).' minute(s) without activity.');
    }

    public function lockNow(Request $request, string $branch): RedirectResponse
    {
        $this->counter($request, $branch);
        Salary::lock();

        return $this->go('index', $branch, 'Salary locked.');
    }

    // ------------------------------------------------------------------ HR settings (owner)

    public function settings(Request $request, string $branch, string $section = 'holidays'): View
    {
        $counter = $this->owner($request, $branch);
        abort_unless(in_array($section, self::SECTIONS, true), 404);

        return view('payroll.settings', [
            'counter' => $counter, 'section' => $section, 'policy' => Salary::row($counter->staff->restaurant_id), 'isSet' => Salary::isSet($counter->staff->restaurant_id),
            'recent' => $section === 'privacy' ? Salary::recent($counter) : collect(), 'minutes' => Salary::MINUTES,
        ]);
    }

    public function saveHolidays(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->owner($request, $branch);
        $input = $request->validate(['monthly_holidays' => ['required', 'integer', 'min:0', 'max:10'], 'weekly_off' => ['required', 'integer', 'between:0,6'], 'open_from' => ['required', 'date_format:H:i'], 'open_to' => ['required', 'date_format:H:i']]);
        $counter->locked(fn (Counter $locked) => Payroll::saveHolidays($locked, $input));

        return $this->go('settings', $branch, 'Holidays and working hours saved.', ['section' => 'holidays']);
    }

    public function saveLeave(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->owner($request, $branch);
        $input = $request->validate(['casual_days' => ['required', 'integer', 'min:0', 'max:60'], 'sick_days' => ['required', 'integer', 'min:0', 'max:60'], 'earned_days' => ['required', 'integer', 'min:0', 'max:60'], 'special_days' => ['required', 'integer', 'min:0', 'max:60'], 'special_name' => ['required', 'string', 'max:40'], 'special_paid' => ['required', 'boolean']]);
        $counter->locked(fn (Counter $locked) => Payroll::saveLeaveTypes($locked, $input));

        return $this->go('settings', $branch, 'Leave types saved.', ['section' => 'leave']);
    }

    public function saveSalary(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->owner($request, $branch);
        $input = $request->validate(['day_basis' => ['required', Rule::in(['days30', 'less_holidays'])], 'absence_deducts' => ['required', 'boolean'], 'unpaid_leave_deducts' => ['required', 'boolean'], 'proration' => ['required', Rule::in(['none', 'calendar'])], 'encash_holidays' => ['required', 'boolean']]);
        $counter->locked(fn (Counter $locked) => Payroll::savePolicy($locked, $input));

        return $this->go('settings', $branch, 'Salary rules saved.', ['section' => 'salary']);
    }

    public function savePassword(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->owner($request, $branch);
        $input = $request->validate(['current' => ['nullable', 'string', 'max:200'], 'login_password' => ['nullable', 'string', 'max:200'], 'new' => ['required', 'string', 'min:6', 'max:200', 'confirmed']]);
        if (blank($input['current'] ?? null) && blank($input['login_password'] ?? null)) {
            return back()->withErrors(['current' => Salary::isSet($counter->staff->restaurant_id) ? 'Enter the current salary password, or use your login password to reset it.' : 'Enter your login password to set the first salary password.']);
        }
        Salary::change($counter, $input['current'] ?? null, $input['login_password'] ?? null, $input['new']);

        return $this->go('settings', $branch, 'Salary password saved.', ['section' => 'privacy']);
    }

    public function saveAccess(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->owner($request, $branch);
        $input = $request->validate(['manager_sees_salary' => ['required', 'boolean'], 'minutes' => ['required', 'integer', Rule::in(Salary::MINUTES)]]);
        Salary::saveAccess($counter, (bool) $input['manager_sees_salary'], (int) $input['minutes']);

        return $this->go('settings', $branch, 'Salary access saved.', ['section' => 'privacy']);
    }

    // ------------------------------------------------------------------ employee actions

    public function status(Request $request, string $branch, string $employee, string $to): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.employees');
        $counter->locked(fn (Counter $locked) => Hr::setActive($locked, (int) $employee, $to === 'activate'));

        return $this->go('index', $branch, $to === 'activate' ? 'Employee activated.' : 'Employee deactivated. They are left out of attendance, leave, advances and the salary sheet.');
    }

    public function destroy(Request $request, string $branch, string $employee): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.employees');
        $counter->locked(fn (Counter $locked) => Hr::delete($locked, (int) $employee));

        return $this->go('index', $branch, 'Employee deleted.');
    }

    public function photo(Request $request, string $branch, string $employee)
    {
        $counter = $this->counter($request, $branch);

        return Images::response(Hr::employee($counter, $employee)->photo_path);
    }

    public function idCard(Request $request, string $branch, string $employee): Response
    {
        $counter = $this->counter($request, $branch, 'payroll.export');
        $row = Hr::employee($counter, $employee);
        $logo = Images::file(DB::table('restaurants')->where('id', $counter->staff->restaurant_id)->value('logo_path'));
        $pdf = EmployeeIdCard::pdf($counter->staff->restaurant->name, $row, $logo);
        $counter->locked(fn (Counter $locked) => $locked->audit('employee.id_card', ['employee_id' => $row->id]));

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="id-card-'.$row->code.'.pdf"']);
    }

    // ------------------------------------------------------------------ bulk upload

    public function bulk(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch, 'payroll.employees');
        $rows = session('hr_bulk');

        return view('payroll.bulk', ['counter' => $counter, 'checked' => $rows ? Hr::bulkCheck($counter, $rows) : null, 'columns' => Hr::TEMPLATE]);
    }

    public function template(Request $request, string $branch)
    {
        $this->counter($request, $branch, 'payroll.employees');
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, Hr::TEMPLATE);
        fputcsv($out, ['Karim Uddin', 'Waiter', '14000', '1990123456789', 'Abul Hossain', 'Rahima Begum', 'Boyra, Khulna', 'B+', '01711-111222', now('Asia/Dhaka')->toDateString()]);
        rewind($out);

        return response((string) stream_get_contents($out), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="employee-template.csv"']);
    }

    public function bulkCheck(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.employees');
        $request->validate(['file' => ['required', 'file', 'max:1024', 'mimes:csv,txt']]);
        $rows = [];
        $handle = fopen($request->file('file')->getRealPath(), 'r');
        $first = true;
        while (($line = fgetcsv($handle)) !== false) {
            if ($first) {
                $first = false;
                $line[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($line[0] ?? ''));
                if (str_starts_with(strtolower((string) $line[0]), 'full name')) {
                    continue;                                         // the template's heading row
                }
            }
            if (array_filter($line, fn ($v) => trim((string) $v) !== '')) {
                $rows[] = array_map(fn ($v) => mb_substr((string) $v, 0, 300), $line);
            }
        }
        fclose($handle);
        if ($rows === [] || count($rows) > 500) {
            return back()->withErrors(['file' => $rows === [] ? 'The file has no employee rows.' : 'Upload at most 500 employees at a time.']);
        }
        session(['hr_bulk' => $rows]);

        return $this->go('bulk', $branch, 'Checked '.count($rows).' row(s). Review them, then import the ready ones.');
    }

    public function bulkConfirm(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.employees');
        $rows = session('hr_bulk');
        abort_if(blank($rows), 409, 'Upload a file first.');
        if (! Salary::visible($counter)) {
            return redirect()->route('staff.payroll.lock', $branch)->with('status', 'Unlock salary with the salary password to import employees with salaries.');
        }
        $count = $counter->locked(fn (Counter $locked) => Hr::bulkImport($locked, $rows));
        session()->forget('hr_bulk');

        return $this->go('index', $branch, $count.' employee(s) added. ID codes were made automatically; add pictures one by one.');
    }

    // ------------------------------------------------------------------ advances

    public function advances(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);
        $employees = Hr::employees($counter, true)->filter(fn ($e) => in_array((int) $counter->branch->id, Hr::assignments($e->id), true))->values();

        return view('payroll.advances', ['counter' => $counter, 'advances' => Hr::advances($counter), 'employees' => $employees, 'methods' => Counter::METHODS]);
    }

    public function giveAdvance(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'payroll.advances');
        $input = $request->validate(['employee_id' => ['required', 'integer', 'min:1'], 'key' => ['required', 'uuid'], 'amount' => ['required', 'string', Money::INPUT], 'months' => ['required', 'integer', 'min:1', 'max:36'], 'method' => ['required', Rule::in(array_keys(Counter::METHODS))], 'reference' => ['nullable', 'string', 'max:120'], 'reason' => ['nullable', 'string', 'max:250']]);
        $counter->locked(fn (Counter $locked) => Hr::giveAdvance($locked, (int) $input['employee_id'], $input));

        return $this->go('advances', $branch, 'Advance recorded.');
    }

    // ------------------------------------------------------------------ attendance (day entry, report, rules)

    private function date(Request $request, string $key = 'date'): string
    {
        $input = $request->validate([$key => ['nullable', 'date_format:Y-m-d']]);

        return $input[$key] ?? now('Asia/Dhaka')->toDateString();
    }

    public function attendance(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);
        $date = $this->date($request);

        return view('payroll.attendance', ['counter' => $counter, 'date' => $date, 'rows' => Attendance::day($counter, $date), 'rules' => Attendance::rules($counter), 'future' => $date > now('Asia/Dhaka')->toDateString()]);
    }

    public function attendanceReport(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);
        $input = $request->validate(['view' => ['nullable', Rule::in(['day', 'month'])], 'date' => ['nullable', 'date_format:Y-m-d'], 'month' => ['nullable', 'date_format:Y-m']]);
        $view = $input['view'] ?? 'day';
        $date = $input['date'] ?? now('Asia/Dhaka')->subDay()->toDateString();
        $month = $input['month'] ?? now('Asia/Dhaka')->format('Y-m');

        return view('payroll.attendance-report', [
            'counter' => $counter, 'view' => $view, 'date' => $date, 'month' => $month, 'rules' => Attendance::rules($counter),
            'rows' => $view === 'day' ? Attendance::day($counter, $date) : collect(), 'summary' => $view === 'month' ? Attendance::month($counter, $month) : collect(),
        ]);
    }

    public function attendanceSettings(Request $request, string $branch): View
    {
        $counter = $this->owner($request, $branch);

        return view('payroll.attendance-settings', ['counter' => $counter, 'rules' => Attendance::rules($counter), 'red' => Attendance::RED, 'grace' => Attendance::GRACE]);
    }

    public function saveAttendanceSettings(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->owner($request, $branch);
        $input = $request->validate(['start' => ['required', 'date_format:H:i'], 'grace' => ['required', 'integer', 'min:0', 'max:30'], 'red' => ['required', 'integer', Rule::in(Attendance::RED)]]);
        $counter->locked(fn (Counter $locked) => Attendance::saveRules($locked, $input['start'], (int) $input['grace'], (int) $input['red']));

        return $this->go('attendance.settings', $branch, 'Attendance rules saved.');
    }
}
