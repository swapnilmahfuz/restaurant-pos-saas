@extends('layout')
@section('title', 'Expenses · '.$counter->branch->name)
@section('actions')
    @include('reports.filter', ['all' => false])
@endsection
@section('content')
    @include('reports.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <p>{{ $label }}: recorded {{ $m($total) }}, paid {{ $m($paid) }}, unpaid {{ $m($total - $paid) }}. The full amount counts in profit and loss, even the unpaid part.</p>
    @if ($counter->can('reports.expenses'))
        <section>
            <h2>Record an expense</h2>
            <form method="POST" class="form-grid" action="{{ route('staff.reports.expenses.store', $counter->branch) }}">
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
                <div class="wide"><button type="submit">Save expense</button></div>
            </form>
        </section>
    @endif
    <table>
        <thead><tr><th>Date</th><th>Category</th><th>Description</th><th>Amount</th><th>Paid</th><th>Unpaid</th><th>Status</th>@if ($counter->staff->role === 'owner')<th></th>@endif</tr></thead>
        <tbody>
            @forelse ($list as $expense)
                @php($day = substr($expense->expense_date, 0, 10))
                <tr>
                    <td>{{ $day }}</td><td>{{ $expense->category }}</td><td>{{ $expense->description }}@if ($expense->reference) ({{ $expense->reference }})@endif</td>
                    <td>{{ $m($expense->amount_minor) }}</td><td>{{ $m($expense->paid_minor) }}</td><td>{{ $m($expense->amount_minor - $expense->paid_minor) }}</td>
                    <td>{{ ucfirst($expense->status) }}@if ($expense->void_reason) — {{ $expense->void_reason }}@endif</td>
                    @if ($counter->staff->role === 'owner')
                        <td class="row-actions">
                            @if ($expense->status === 'active')<a class="button small" href="#edit-{{ $expense->id }}">Edit</a>@endif
                            @unless (in_array($day, $closedDays, true))<a class="button small danger" href="#delete-{{ $expense->id }}">Delete</a>@else<small>Day closed</small>@endunless
                        </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="8">No expenses in this period.</td></tr>
            @endforelse
        </tbody>
    </table>
    @if ($counter->staff->role === 'owner')
        @foreach ($list as $expense)
            @php($day = substr($expense->expense_date, 0, 10))
            @if ($expense->status === 'active')
                <div class="modal" id="edit-{{ $expense->id }}">
                    <a class="modal-backdrop" href="#" aria-label="Close"></a>
                    <div class="modal-box" role="dialog" aria-label="Edit expense">
                        <div class="modal-head"><h2>Edit expense</h2><a class="modal-close" href="#" aria-label="Close">×</a></div>
                        <form method="POST" action="{{ route('staff.reports.expenses.update', [$counter->branch, $expense->id]) }}">
                            @csrf
                            <label>Date <input type="date" name="expense_date" value="{{ $day }}" max="{{ $today }}" required></label>
                            <label>Category <select name="category">@foreach ($categories as $category)<option @selected($category === $expense->category)>{{ $category }}</option>@endforeach</select></label>
                            <label>Description <input name="description" value="{{ $expense->description }}" maxlength="200" required></label>
                            <label>Amount <input name="amount" value="{{ $m($expense->amount_minor) }}" inputmode="decimal" required></label>
                            <label>Paid <input name="paid" value="{{ $m($expense->paid_minor) }}" inputmode="decimal"></label>
                            <label>Reference <input name="reference" value="{{ $expense->reference }}" maxlength="120"></label>
                            <label>Reason for the change <input name="reason" maxlength="250" required></label>
                            @if (in_array($day, $closedDays, true))<p class="sandbox">This day is closed. The change is allowed, with a reason, and is kept in the audit trail.</p>@endif
                            <div class="modal-actions"><a class="button" href="#">Cancel</a><button type="submit">Save changes</button></div>
                        </form>
                    </div>
                </div>
            @endif
            @unless (in_array($day, $closedDays, true))
                <div class="modal" id="delete-{{ $expense->id }}">
                    <a class="modal-backdrop" href="#" aria-label="Close"></a>
                    <div class="modal-box" role="dialog" aria-label="Delete expense">
                        <div class="modal-head"><h2>Delete this expense?</h2><a class="modal-close" href="#" aria-label="Close">×</a></div>
                        <p>“{{ $expense->description }}” ({{ $m($expense->amount_minor) }}) will be deleted for good. It cannot be brought back. Only a short note of who deleted it and when stays in the audit log.</p>
                        <form method="POST" action="{{ route('staff.reports.expenses.delete', [$counter->branch, $expense->id]) }}">
                            @csrf
                            <div class="modal-actions"><a class="button" href="#">Cancel</a><button type="submit" class="danger">Delete for good</button></div>
                        </form>
                    </div>
                </div>
            @endunless
        @endforeach
    @endif
    @include('pos.pages', ['pages' => $list])
@endsection
