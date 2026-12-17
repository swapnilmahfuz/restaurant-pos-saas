<?php

namespace App\Http\Controllers;

use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use App\Domain\Reports\Closing;
use App\Domain\Reports\Expenses;
use App\Domain\Reports\Export;
use App\Domain\Reports\Period;
use App\Domain\Reports\Scope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportsController
{
    private function counter(Request $request, string $branch, string $permission): Counter
    {
        $counter = Counter::reports($request->user('staff'), $branch);
        abort_unless($counter->can($permission), 403);

        return $counter;
    }

    /** @return array{0:string,1:string,2:string} */
    private function period(Request $request, Counter $counter, string $default = 'today'): array
    {
        $input = $request->validate([
            'range' => ['nullable', Rule::in(array_keys(Period::RANGES))],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'], 'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from'],
        ]);

        return Period::resolve($input['range'] ?? $default, $input['from'] ?? null, $input['to'] ?? null, $counter->branch->business_day_cutoff ?? '00:00');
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

        return view('reports.dashboard', [
            'counter' => $counter, 'summary' => $summary, 'daily' => $sales->daily($from, $to), 'status' => $sales->orderStatus($from, $to), 'mix' => $sales->paymentMix($from, $to), 'methods' => $sales->paymentBreakdown($from, $to), 'types' => $sales->typeBreakdown($from, $to)[0], 'channels' => $sales->typeBreakdown($from, $to)[1], 'from' => $from, 'to' => $to, 'label' => $label,
            'range' => $request->input('from') ? null : ($request->input('range', 'today')), 'all' => $this->all($request),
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
            'range' => $request->input('from') ? null : ($request->input('range', 'month')), 'all' => $this->all($request),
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
            'counter' => $counter, 'list' => $list, 'from' => $from, 'to' => $to, 'label' => $label, 'range' => $request->input('from') ? null : ($request->input('range', 'month')),
            'categories' => Expenses::CATEGORIES, 'total' => (int) (clone $active)->sum('amount_minor'), 'paid' => (int) (clone $active)->sum('paid_minor'),
            'today' => Period::today($counter->branch->business_day_cutoff ?? '00:00'),
            'closedDays' => $counter->rows('cash_closings')->where('status', 'closed')->whereBetween('business_date', [$from, $to])->pluck('business_date')->map(fn ($d) => substr($d, 0, 10))->all(),
        ]);
    }

    private function expenseRules(): array
    {
        return [
            'expense_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'category' => ['required', Rule::in(Expenses::CATEGORIES)],
            'description' => ['required', 'string', 'max:200'], 'amount' => ['required', 'string', Money::INPUT], 'paid' => ['nullable', 'string', Money::INPUT],
            'reference' => ['nullable', 'string', 'max:120'], 'method' => ['nullable', Rule::in([...array_keys(Counter::METHODS), 'none'])],
        ];
    }

    public function storeExpense(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reports.expenses');
        $input = $request->validate($this->expenseRules() + ['key' => ['required', 'uuid']]);
        $counter->locked(fn (Counter $locked) => Expenses::record($locked, $input));

        return to_route('staff.reports.expenses', $branch)->with('status', 'Expense saved.');
    }

    public function updateExpense(Request $request, string $branch, string $expense): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reports.view');
        $input = $request->validate($this->expenseRules() + ['reason' => ['required', 'string', 'max:250']]);
        $counter->locked(fn (Counter $locked) => Expenses::update($locked, (int) $expense, $input));

        return to_route('staff.reports.expenses', $branch)->with('status', 'Expense changed and recorded in the audit trail.');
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

    // ---- cash closing

    private function date(Request $request, Counter $counter): string
    {
        return $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? Period::today($counter->branch->business_day_cutoff ?? '00:00');
    }

    public function cash(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch, 'reports.cash');
        $date = $this->date($request, $counter);
        $closing = Closing::find($counter, $date);

        return view('reports.cash', [
            'counter' => $counter, 'date' => $date, 'closing' => $closing, 'cash' => Closing::cash($counter, $date), 'open' => Closing::openBills($counter),
            'denominations' => Closing::DENOMINATIONS, 'checklist' => Closing::CHECKLIST,
            'counts' => $closing ? json_decode($closing->denominations, true) : [], 'ticked' => $closing ? json_decode($closing->checklist, true) : [],
        ]);
    }

    public function saveCash(Request $request, string $branch): RedirectResponse|JsonResponse
    {
        $counter = $this->counter($request, $branch, 'reports.cash');
        $input = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'], 'opening_float' => ['nullable', 'string', Money::INPUT],
            'denominations' => ['nullable', 'array'], 'denominations.*' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'checklist' => ['nullable', 'array'], 'checklist.*' => ['string', 'max:20'], 'handover_to' => ['nullable', 'string', 'max:80'], 'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $counter->locked(fn (Counter $locked) => Closing::save($locked, $input['date'], $input));
        if ($request->wantsJson()) {
            return response()->json(['saved' => true]);
        }

        return to_route('staff.reports.cash', [$branch, 'date' => $input['date']])->with('status', 'Draft saved.');
    }

    public function closeCash(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reports.cash');
        $date = $request->validate(['date' => ['required', 'date_format:Y-m-d']])['date'];
        $counter->locked(fn (Counter $locked) => Closing::close($locked, $date));

        return to_route('staff.reports.cash', [$branch, 'date' => $date])->with('status', 'The day is closed.');
    }

    public function reopenCash(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'reports.view');
        $input = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:250']]);
        $counter->locked(fn (Counter $locked) => Closing::reopen($locked, $input['date'], $input['reason']));

        return to_route('staff.reports.cash', [$branch, 'date' => $input['date']])->with('status', 'The day was reopened and the owner action is audited.');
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
