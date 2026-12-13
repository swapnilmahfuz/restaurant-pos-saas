<?php

namespace App\Domain\Payroll;

use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/** Payslips (PDF) and Excel reports. Amounts need payroll.salary; the downloads need payroll.export. */
final class Reports
{
    private static function money(int $minor): float
    {
        return round($minor / 100, 2);
    }

    public static function payslip(Counter $counter, int $line): string
    {
        abort_unless($counter->can('payroll.export') && $counter->can('payroll.salary'), 403);
        $row = DB::table('payroll_lines as l')->join('employees as e', fn ($j) => $j->on('e.restaurant_id', '=', 'l.restaurant_id')->on('e.id', '=', 'l.employee_id'))
            ->join('payroll_runs as r', fn ($j) => $j->on('r.restaurant_id', '=', 'l.restaurant_id')->on('r.id', '=', 'l.run_id'))
            ->where('l.restaurant_id', $counter->staff->restaurant_id)->where('l.id', $line)->firstOrFail(['l.*', 'e.name', 'e.designation', 'r.month', 'r.status as run_status']);
        abort_unless($row->run_status === 'finalized', 409, 'Payslips are available after the payroll is finalised.');
        $details = json_decode($row->details, true);
        $m = fn (int $minor) => Money::display($minor);
        $pdf = new \FPDF('P', 'mm', 'A5');
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', 'B', 14);
        $pdf->Cell(0, 8, $counter->staff->restaurant->name, 0, 1);
        $pdf->SetFont('Helvetica', '', 11);
        $pdf->Cell(0, 6, 'Payslip '.$row->month, 0, 1);
        $pdf->Ln(2);
        $pdf->Cell(0, 6, self::ascii($row->name).($row->designation ? ' - '.self::ascii($row->designation) : ''), 0, 1);
        $pdf->Ln(2);
        foreach ([
            ['Monthly salary', $m((int) $details['salary_minor'])], ['Gross for the month', $m((int) $row->gross_minor)], ['Absence and unpaid leave deduction', '-'.$m((int) $row->deduction_minor)],
            ['Advance recovery', '-'.$m((int) $row->recovery_minor)], ['Corrections', $m((int) $row->adjustment_minor)],
        ] as [$label, $value]) {
            $pdf->Cell(85, 6, $label);
            $pdf->Cell(0, 6, $value, 0, 1, 'R');
        }
        $pdf->SetFont('Helvetica', 'B', 11);
        $pdf->Cell(85, 8, 'Net pay');
        $pdf->Cell(0, 8, $m((int) $row->net_minor), 0, 1, 'R');
        $pdf->SetFont('Helvetica', '', 10);
        $pdf->Cell(0, 6, 'Payment: '.($row->net_minor <= $row->paid_minor ? 'paid' : 'not paid yet'), 0, 1);

        return $pdf->Output('S');
    }

    private static function ascii(string $text): string
    {
        return preg_replace('/[^\x20-\x7E]/', '?', $text);
    }

    /** @return array{0:string,1:array<int,string>,2:array<int,array<int,mixed>>} */
    public static function rows(Counter $counter, string $type, ?string $month): array
    {
        abort_unless($counter->can('payroll.export'), 403);
        $salary = $counter->can('payroll.salary');
        $employees = Hr::employees($counter);
        if ($type === 'employees') {
            $branches = DB::table('branches')->where('restaurant_id', $counter->staff->restaurant_id)->pluck('name', 'id');

            return ['Employees', ['Name', 'Designation', 'Phone', 'Joined', 'Left', 'Main branch', 'Active', 'Monthly salary'], $employees->map(fn ($e) => [$e->name, $e->designation, $e->phone, substr($e->joined_on, 0, 10), $e->left_on ? substr($e->left_on, 0, 10) : null, $branches[$e->primary_branch_id] ?? null, $e->is_active ? 'yes' : 'no', $salary ? self::money((int) $e->salary_minor) : null])->all()];
        }
        abort_unless($month && preg_match('/\A\d{4}-\d{2}\z/', $month), 422);
        if ($type === 'attendance') {
            $from = $month.'-01';
            $to = date('Y-m-t', strtotime($from));
            $rows = DB::table('attendance as a')->join('employees as e', fn ($j) => $j->on('e.restaurant_id', '=', 'a.restaurant_id')->on('e.id', '=', 'a.employee_id'))
                ->where('a.restaurant_id', $counter->staff->restaurant_id)->whereIn('a.employee_id', $employees->pluck('id'))->whereBetween('a.work_date', [$from, $to])->orderBy('a.work_date')->orderBy('e.name')->limit(50000)->get(['a.*', 'e.name']);

            return ['Attendance '.$month, ['Date', 'Employee', 'Status', 'In', 'Out', 'Note'], $rows->map(fn ($a) => [substr($a->work_date, 0, 10), $a->name, $a->status, $a->check_in, $a->check_out, $a->note])->all()];
        }
        abort_unless($salary, 403);
        if ($type === 'advances') {
            return ['Advances', ['Given', 'Employee', 'Amount', 'Months', 'Recovered', 'Left', 'Method'], Hr::advances($counter)->map(fn ($a) => [$a->given_at, $a->name, self::money((int) $a->amount_minor), $a->months, self::money((int) $a->recovered_minor), self::money((int) $a->amount_minor - (int) $a->recovered_minor), $a->method])->all()];
        }
        $run = DB::table('payroll_runs')->where('restaurant_id', $counter->staff->restaurant_id)->where('month', $month)->firstOrFail();

        return ['Payroll '.$month, ['Employee', 'Branch', 'Gross', 'Deduction', 'Advance recovery', 'Corrections', 'Net', 'Paid', 'Status'],
            Payroll::lines($counter, $run->id)->map(fn ($l) => [$l->name, $l->branch, self::money((int) $l->gross_minor), self::money((int) $l->deduction_minor), self::money((int) $l->recovery_minor), self::money((int) $l->adjustment_minor), self::money((int) $l->net_minor), self::money((int) $l->paid_minor), $run->status])->all()];
    }

    public static function write(Counter $counter, string $type, ?string $month): string
    {
        [$name, $header, $rows] = self::rows($counter, $type, $month);
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName(substr($name, 0, 31));
        $writer->addRow(Row::fromValues($header));
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->close();

        return $path;
    }
}
