@extends('layout')
@section('title', 'Expenses · '.$counter->branch->name)
@section('content')
    @include('reports.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    @include('reports.filter', ['all' => false])
    <p>{{ $label }}: recorded {{ $m($total) }}, paid {{ $m($paid) }}, unpaid {{ $m($total - $paid) }}. The full amount counts in profit and loss, even the unpaid part.</p>
    @if ($counter->can('reports.expenses'))
        <section>
            <h2>Record an expense</h2>
            <form method="POST" action="{{ route('staff.reports.expenses.store', $counter->branch) }}">
                @csrf
                <input type="hidden" name="key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <label>Date <input type="date" name="expense_date" value="{{ old('expense_date', $today) }}" max="{{ $today }}" required></label>
                <label>Category <select name="category">@foreach ($categories as $category)<option>{{ $category }}</option>@endforeach</select></label>
                <label>Description <input name="description" maxlength="200" required></label>
                <label>Amount <input name="amount" inputmode="decimal" required maxlength="12"></label>
                <label>Paid so far (blank = fully paid) <input name="paid" inputmode="decimal" maxlength="12"></label>
                <label>Paid by
                    <select name="method">
                        <option value="cash">Cash from the till</option>
                        @foreach ($counter->methods() as $code)@unless ($code === 'cash')<option value="{{ $code }}">{{ \App\Domain\Pos\Counter::METHODS[$code] }}</option>@endunless @endforeach
                        <option value="none">Not from the till (paid elsewhere or not paid yet)</option>
                    </select>
                </label>
                <label>Reference (optional) <input name="reference" maxlength="120"></label>
                <button type="submit">Save expense</button>
            </form>
        </section>
    @endif
    <table>
        <thead><tr><th>Date</th><th>Category</th><th>Description</th><th>Amount</th><th>Paid</th><th>Unpaid</th><th>Status</th></tr></thead>
        <tbody>
            @forelse ($list as $expense)
                <tr>
                    <td>{{ substr($expense->expense_date, 0, 10) }}</td><td>{{ $expense->category }}</td><td>{{ $expense->description }}@if ($expense->reference) ({{ $expense->reference }})@endif</td>
                    <td>{{ $m($expense->amount_minor) }}</td><td>{{ $m($expense->paid_minor) }}</td><td>{{ $m($expense->amount_minor - $expense->paid_minor) }}</td>
                    <td>{{ ucfirst($expense->status) }}@if ($expense->void_reason) — {{ $expense->void_reason }}@endif</td>
                </tr>
                @if ($counter->staff->role === 'owner' && $expense->status === 'active')
                    <tr><td colspan="7">
                        <details><summary>Edit or void (owner)</summary>
                            <form method="POST" action="{{ route('staff.reports.expenses.update', [$counter->branch, $expense->id]) }}">
                                @csrf
                                <label>Date <input type="date" name="expense_date" value="{{ substr($expense->expense_date, 0, 10) }}" max="{{ $today }}" required></label>
                                <label>Category <select name="category">@foreach ($categories as $category)<option @selected($category === $expense->category)>{{ $category }}</option>@endforeach</select></label>
                                <label>Description <input name="description" value="{{ $expense->description }}" maxlength="200" required></label>
                                <label>Amount <input name="amount" value="{{ $m($expense->amount_minor) }}" required></label>
                                <label>Paid <input name="paid" value="{{ $m($expense->paid_minor) }}"></label>
                                <label>Reference <input name="reference" value="{{ $expense->reference }}" maxlength="120"></label>
                                <label>Reason for the change <input name="reason" maxlength="250" required></label>
                                <button type="submit">Save change</button>
                            </form>
                            <form method="POST" action="{{ route('staff.reports.expenses.void', [$counter->branch, $expense->id]) }}">
                                @csrf
                                <label>Reason for voiding <input name="reason" maxlength="250" required></label>
                                <button type="submit">Void expense</button>
                            </form>
                        </details>
                    </td></tr>
                @endif
            @empty
                <tr><td colspan="7">No expenses in this period.</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('pos.pages', ['pages' => $list])
@endsection
