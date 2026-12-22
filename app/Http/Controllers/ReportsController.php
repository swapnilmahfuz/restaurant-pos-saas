<?php

namespace App\Http\Controllers;

use App\Domain\Commercial\ModuleAccess;
use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use App\Domain\Reports\CashCheck;
use App\Domain\Reports\Expenses;
use App\Domain\Reports\Export;
use App\Domain\Reports\Period;
use App\Domain\Reports\Scope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportsController
{
    private function counter(Request $request, string $branch, string $permission): Counter
    {
        $counter = Counter::reports($request->user('staff'), $branch);
        abort_unless($counter->can($permission), 403);

        return $counter;
    }

    /** The ready-made range shown in the date row, or null for custom dates. */
    private function rangeName(Request $request, string $default): ?string
    {
        $range = (string) $request->input('range', '');
        if (array_key_exists($range, Period::RANGES)) {
            return $range;
        }

        return $range === 'custom' || $request->input('from') ? null : $default;
    }

    /** @return array{0:string,1:string,2:string} */
    private function period(Request $request, Counter $counter, string $default = 'today'): array
    {
        $input = $request->validate([
            'range' => ['nullable', Rule::in([...array_keys(Period::RANGES), 'custom'])],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'], 'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from'],
        ]);

        $preset = array_key_exists((string) ($input['range'] ?? ''), Period::RANGES);   // a ready-made range wins; dates count only as "Custom dates"

        return Period::resolve($input['range'] ?? $default, $preset ? null : ($input['from'] ?? null), $preset ? null : ($input['to'] ?? null), $counter->branch->business_day_cutoff ?? '00:00');
    }

    private function all(Request $request): bool
    {
        return $request->boolean('all');
    }

    public function dashboard(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch, 'reports.view');
        [$from, $to, $label] = $this->period($request, $counter);
        $sales = Scope::sales($counter, $this->all($request));
        $summary = $sales->summary($from, $to);

        // Active orders opens the kitchen board when the kitchen is licensed for this person (as the sidebar does), otherwise Ready to serve
        $staff = $request->user('staff');
        $kitchen = app(ModuleAccess::class)->forBranch($staff, $counter->branch->id)->contains('code', 'kitchen') && in_array($staff->role, ['owner', 'manager', 'cashier', 'chef'], true);
        $activeUrl = $this->all($request) ? null : route($kitchen ? 'staff.kitchen.index' : 'staff.pos.ready', $counter->branch);

        return view('reports.dashboard', [
            'activeUrl' => $activeUrl, 'counter' => $counter, 'summary' => $summary, 'daily' => $sales->daily($from, $to), 'status' => $sales->orderStatus($from, $to), 'mix' => $sales->paymentMix($from, $to), 'methods' => $sales->paymentBreakdown($from, $to), 'types' => $sales->typeBreakdown($from, $to)[0], 'channels' => $sales->typeBreakdown($from, $to)[1], 'from' => $from, 'to' => $to, 'label' => $label,
            'range' => $this->rangeName($request, 'today'), 'all' => $this->all($request),
        ]);
    }

    public function pnl(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch, 'reports.view');
        [$from, $to, $label] = $this->period($request, $counter, 'month');
        $by = $request->validate(['by' => ['nullable', Rule::in(['day', 'week', 'month', 'year'])]])['by'] ?? 'day';
        $rows = Scope::sales($counter, $this->all($request))->profit($from, $to, $by);

        return view('reports.pnl', [
            'counter' => $counter, 'rows' => $rows, 'from' => $from, 'to' => $to, 'label' => $label, 'by' => $by,
            'range' => $this->rangeName($request, 'month'), 'all' => $this->all($request),
            'totals' => ['net' => array_sum(array_column($rows, 'net_sales')), 'expenses' => array_sum(array_column($rows, 'expenses')), 'transfer_loss' => array_sum(array_column($rows, 'transfer_loss')), 'profit' => array_sum(array_column($rows, 'profit'))],
        ]);
    }

    // ---- expenses

    public function expenses(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch, 'reports.view');
        [$from, $to, $label] = $this->period($request, $counter, 'month');
        $list = $counter->rows('expenses')->whereBetween('expense_date', [$from, $to])->orderByDesc('expense_date')->orderByDesc('id')->simplePaginate(40)->withQueryString();
        $active = $counter->rows('expenses')->whereBetween('expense_date', [$from, $to])->where('status', 'active');

        return view('reports.expenses', [
            'counter' => $counter, 'list' => $list, 'from' => $from, 'to' => $to, 'label' => $label, 'range' => $this->rangeName($request, 'month'),
            'categories' => Expenses::categories($counter->staff->restaurant_id), 'total' => (int) (clone $active)->sum('amount_minor'), 'paid' => (int) (clone $active)->sum('paid_minor'),
            'count' => (clone $active)->count(), 'byCategory' => (clone $active)->selectRaw('category, SUM(amount_minor) as total')->groupBy('category')->orderByDesc('total')->pluck('total', 'category')->map(fn ($v) => (int) $v)->all(),
            'managed' => Expenses::managedIds($counter, $list->pluck('id')->all()),
            'today' => Period::today($counter->branch->business_day_cutoff ?? '00:00'),
            'closedDays' => $counter->rows('daily_cash_checks')->where('status', 'closed')->whereBetween('business_date', [$from, $to])->pluck('business_date')->map(fn ($d) => substr($d, 0, 10))->all(),
        ]);
    }

    private function expenseRules(): array
    {
        return [
            'expense_date' => ['required', 'date_format:Y-m-d'], 'payment_date' => ['nullable', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:200'], 'amount' => ['required', 'string', Money::INPUT], 'paid' => ['nullable', 'string', Money::INPUT],
            'reference' => ['nullable', 'string', 'max:120'], 'method' => ['nullable', Rule::in([...array_keys(Counter::METHODS), 'none'])],
        ];
    }

    private function expenseCategory(Counter $counter): array
    {
        return ['category' => ['required', Rule::in(Expenses::categories($counter->staff->restaurant_id))]];
    }

    public function storeExpense(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reports.expenses');
        $input = $request->validate($this->expenseRules() + $this->expenseCategory($counter) + ['key' => ['required', 'uuid']]);
        $counter->locked(fn (Counter $locked) => Expenses::record($locked, $input));

        return to_route('staff.reports.expenses', $branch)->with('status', 'Expense saved.');
    }

    public function updateExpense(Request $request, string $branch, string $expense): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reports.view');
        $input = $request->validate($this->expenseRules() + $this->expenseCategory($counter) + ['version' => ['nullable', 'integer', 'min:1']]);
        $counter->locked(fn (Counter $locked) => Expenses::update($locked, (int) $expense, $input));

        return to_route('staff.reports.expenses', $branch)->with('status', 'Expense saved.');
    }

    public function payExpense(Request $request, string $branch, string $expense): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reports.expenses');
        $input = $request->validate(['method' => ['nullable', Rule::in([...array_keys(Counter::METHODS), 'none'])], 'version' => ['nullable', 'integer', 'min:1']]);
        $counter->locked(fn (Counter $locked) => Expenses::markPaid($locked, (int) $expense, $input['method'] ?? null, isset($input['version']) ? (int) $input['version'] : null));

        return to_route('staff.reports.expenses', $branch)->with('status', 'Marked paid: only the remaining balance was posted today.');
    }

    public function addExpenseCategory(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reports.view');
        $input = $request->validate(['category_name' => ['required', 'string', 'max:40']]);
        $counter->locked(fn (Counter $locked) => Expenses::addCategory($locked, $input['category_name']));

        return to_route('staff.reports.expenses', $branch)->with('status', 'Category added.');
    }

    public function voidExpense(Request $request, string $branch, string $expense): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reports.view');
        $reason = $request->validate(['reason' => ['required', 'string', 'max:250']])['reason'];
        $counter->locked(fn (Counter $locked) => Expenses::void($locked, (int) $expense, $reason));

        return to_route('staff.reports.expenses', $branch)->with('status', 'Expense voided.');
    }

    public function deleteExpense(Request $request, string $branch, string $expense): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reports.view');
        $counter->locked(fn (Counter $locked) => Expenses::delete($locked, (int) $expense));

        return to_route('staff.reports.expenses', $branch)->with('status', 'Expense deleted for good.');
    }

    // ---- cash checking and the daily report

    private function date(Request $request, Counter $counter): string
    {
        return $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? Period::today($counter->branch->business_day_cutoff ?? '00:00');
    }

    /** The shift asked for (1..n), the first shift when shifts are on and none was asked, 0 when the whole day is checked. */
    private function shift(Request $request, Counter $counter): int
    {
        $shifts = CashCheck::shifts($counter);
        $asked = (int) $request->input('shift', 0);

        return $shifts === [] ? 0 : (collect($shifts)->contains('order', $asked) ? $asked : $shifts[0]['order']);
    }

    public function cash(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch, 'reports.cash');
        $date = $this->date($request, $counter);
        $order = $this->shift($request, $counter);
        $shifts = array_map(fn ($shift) => $shift + ['closed' => optional(CashCheck::find($counter, $date, $shift['order']))->status === 'closed'], CashCheck::shifts($counter));

        return view('reports.cash', [
            'counter' => $counter, 'date' => $date, 'order' => $order, 'shifts' => $shifts, 'report' => CashCheck::report($counter, $date, $order),
            'denominations' => CashCheck::DENOMINATIONS, 'today' => Period::today($counter->branch->business_day_cutoff ?? '00:00'),
        ]);
    }

    public function saveCash(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reports.cash');
        $input = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'], 'shift' => ['nullable', 'integer', 'min:0', 'max:4'], 'op' => ['required', 'uuid'], 'revision' => ['required', 'integer', 'min:0'],
            'starting' => ['nullable', 'string', 'max:14'], 'bank' => ['nullable', 'string', 'max:14'], 'bkash' => ['nullable', 'string', 'max:14'], 'other' => ['nullable', 'string', 'max:14'],
            'savings' => ['nullable', 'string', 'max:14'], 'others' => ['nullable', 'string', 'max:14'],
            'counts' => ['nullable', 'array'], 'counts.*' => ['nullable', 'integer', 'min:0', 'max:1000000'], 'explanation' => ['nullable', 'string', 'max:300'],
        ]);
        $order = (int) ($input['shift'] ?? 0);
        $counter->locked(fn (Counter $locked) => CashCheck::save($locked, $input['date'], $order, $input));

        return to_route('staff.reports.cash', [$branch, 'date' => $input['date'], 'shift' => $order])->with('status', 'Cash checking saved.');
    }

    public function closeCash(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reports.cash');
        $input = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'shift' => ['nullable', 'integer', 'min:0', 'max:4']]);
        $order = (int) ($input['shift'] ?? 0);
        $counter->locked(fn (Counter $locked) => CashCheck::close($locked, $input['date'], $order));

        return to_route('staff.reports.cash', [$branch, 'date' => $input['date'], 'shift' => $order])->with('status', $order === 0 ? 'The day is closed.' : 'The shift is closed.');
    }

    public function reopenCash(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reports.view');
        $input = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'shift' => ['nullable', 'integer', 'min:0', 'max:4'], 'reason' => ['required', 'string', 'max:250']]);
        $order = (int) ($input['shift'] ?? 0);
        $counter->locked(fn (Counter $locked) => CashCheck::reopen($locked, $input['date'], $order, $input['reason']));

        return to_route('staff.reports.cash', [$branch, 'date' => $input['date'], 'shift' => $order])->with('status', 'Reopened. The owner action is audited.');
    }

    /** @return list<array> one report for the whole day, or one per shift */
    private function dailyReports(Counter $counter, string $date): array
    {
        $shifts = CashCheck::shifts($counter);

        return $shifts === [] ? [CashCheck::report($counter, $date, 0)] : array_map(fn ($shift) => CashCheck::report($counter, $date, $shift['order']), $shifts);
    }

    public function daily(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch, 'reports.cash');
        $date = $this->date($request, $counter);
        $reports = $this->dailyReports($counter, $date);

        return view('reports.daily', ['counter' => $counter, 'date' => $date, 'reports' => $reports, 'shifts' => CashCheck::shifts($counter) !== []]);
    }

    /** Every expense still unpaid up to the chosen day. The picture is offered once that day's daily report has been saved. */
    public function due(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch, 'reports.cash');
        $date = min($this->date($request, $counter), Period::today($counter->branch->business_day_cutoff ?? '00:00'));
        $rows = $counter->rows('expenses')->where('status', 'active')->where('expense_date', '<=', $date)->whereColumn('paid_minor', '<', 'amount_minor')
            ->orderBy('expense_date')->orderBy('id')->get(['expense_date', 'category', 'description', 'amount_minor', 'paid_minor'])
            ->map(fn ($e) => ['date' => substr((string) $e->expense_date, 0, 10), 'name' => $e->description, 'type' => $e->category, 'due' => (int) $e->amount_minor - (int) $e->paid_minor])->all();
        $saved = collect($this->dailyReports($counter, $date))->every(fn ($r) => $r['saved']);

        return view('reports.due', ['counter' => $counter, 'date' => $date, 'rows' => $rows, 'total' => array_sum(array_column($rows, 'due')), 'saved' => $saved]);
    }

    public function dailyCsv(Request $request, string $branch): StreamedResponse
    {
        $counter = $this->counter($request, $branch, 'reports.cash');
        $date = $this->date($request, $counter);
        $reports = $this->dailyReports($counter, $date);
        $safe = fn ($value) => preg_match('/^[=+\-@\t\r]/', (string) $value) ? "'".$value : (string) $value;
        $m = fn (int $minor) => number_format($minor / 100, 2, '.', '');

        return response()->streamDownload(function () use ($reports, $date, $counter, $safe, $m) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Daily cash checking', $date, $safe($counter->branch->name), 'Asia/Dhaka', 'BDT', 'generated '.now('Asia/Dhaka')->format('Y-m-d H:i')]);
            fputcsv($out, ['Shift', 'Status', 'Starting cash', 'Net sales', 'Expenses paid (cash)', 'Bank POS', 'bKash', 'Other payments', 'Savings / owner transfer', 'Expected cash', 'Counted cash', 'Difference']);
            foreach ($reports as $r) {
                fputcsv($out, [$safe($r['name'] ?? 'Whole day'), $r['closed'] ? 'Closed' : ($r['saved'] ? 'Saved, open' : 'Not saved'), $m($r['manual']['starting']), $m($r['sales']), $m($r['paid']), $m($r['manual']['bank']), $m($r['manual']['bkash']), $m($r['manual']['other']), $m($r['manual']['savings']), $m($r['expected']), $r['counted'] ? $m($r['actual']) : 'not counted', $r['difference'] === null ? '' : $m($r['difference'])]);
            }
            fputcsv($out, []);
            fputcsv($out, ['Expense', 'Type', 'Paid amount']);
            foreach ($reports as $r) {
                foreach ($r['expenses'] as $e) {
                    fputcsv($out, [$safe($e['name']), $e['type'], $m($e['amount'])]);
                }
            }
            fclose($out);
        }, 'daily-cash-'.$date.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ---- Excel

    public function exports(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch, 'reports.export');
        [$from, $to, $label] = $this->period($request, $counter, 'month');

        return view('reports.export', ['counter' => $counter, 'types' => Export::TYPES, 'from' => $from, 'to' => $to, 'all' => $this->all($request)]);
    }

    public function download(Request $request, string $branch, string $type): BinaryFileResponse
    {
        $counter = $this->counter($request, $branch, 'reports.export');
        abort_unless(array_key_exists($type, Export::TYPES), 404);
        $input = $request->validate(['from' => ['required_without:month', 'nullable', 'date_format:Y-m-d'], 'to' => ['required_without:month', 'nullable', 'date_format:Y-m-d'], 'month' => ['nullable', 'date_format:Y-m']]);
        if (! empty($input['month'])) {
            $first = Carbon::createFromFormat('Y-m-d', $input['month'].'-01');
            $input['from'] = $first->toDateString();
            $input['to'] = $first->endOfMonth()->toDateString();
        }
        [$from, $to] = Period::resolve(null, $input['from'], $input['to'], $counter->branch->business_day_cutoff ?? '00:00');
        $path = Export::write($type, Scope::sales($counter, $this->all($request)), $counter, $from, $to);
        $counter->audit('report.exported', ['type' => $type, 'from' => $from, 'to' => $to, 'all_branches' => $this->all($request)]);

        return response()->download($path, "{$type}-{$from}-{$to}.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend(true);
    }
}
