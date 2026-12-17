@extends('layout')
@section('title', 'Expenses · '.$counter->branch->name)
@push('head')<link rel="stylesheet" href="{{ asset('css/expenses.css') }}?v={{ @filemtime(public_path('css/expenses.css')) }}">@endpush
@section('actions')
    @include('reports.filter', ['all' => false])
    @if ($counter->can('reports.expenses'))<a class="button primary" id="add-expense-button" href="#add-expense">Add expense</a>@endif
@endsection
@section('content')
    @include('reports.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    @php($owner = $counter->staff->role === 'owner')
    @php($statusOf = fn ($e) => (int) $e->paid_minor >= (int) $e->amount_minor ? ['paid', 'Paid'] : ((int) $e->paid_minor > 0 ? ['partial', 'Partially paid'] : ['unpaid', 'Unpaid']))
    <div class="exp-cards">
        <div class="exp-card"><b>{{ $m($total) }}</b><span>Total expense</span></div>
        <div class="exp-card paid"><b>{{ $m($paid) }}</b><span>Total paid</span></div>
        <div class="exp-card unpaid"><b>{{ $m($total - $paid) }}</b><span>Total unpaid</span></div>
        <div class="exp-card"><b>{{ $count }}</b><span>Entries</span></div>
    </div>
    <p class="exp-note">{{ $label }}. The full amount counts in profit and loss on the expense date, even the unpaid part. Cash leaves the till on the payment date.</p>
    <section>
        <h2>Recorded expenses</h2>
        <div class="table-scroll"><table>
            <thead><tr><th>Expense</th><th>Category</th><th>Date</th><th class="num">Value</th><th class="num">Paid</th><th class="num">Unpaid</th><th>Status</th><th></th></tr></thead>
            <tbody>
                @forelse ($list as $expense)
                    @php($day = substr($expense->expense_date, 0, 10))
                    @php([$tone, $word] = $statusOf($expense))
                    @php($isManaged = in_array((int) $expense->id, $managed, true))
                    @php($mine = $expense->status === 'active' && ! $isManaged && $counter->can('reports.expenses') && ($owner || $day === $today))
                    <tr>
                        <td>{{ $expense->description }}@if ($expense->reference) <small>({{ $expense->reference }})</small>@endif</td>
                        <td><span class="exp-cat">{{ $expense->category }}</span></td>
                        <td>{{ $day }}</td>
                        <td class="num">{{ $m($expense->amount_minor) }}</td><td class="num">{{ $m($expense->paid_minor) }}</td><td class="num">{{ $m($expense->amount_minor - $expense->paid_minor) }}</td>
                        <td>@if ($expense->status === 'active')<span class="exp-chip {{ $tone }}">{{ $word }}</span>@else<span class="exp-chip unpaid">Voided</span>@endif</td>
                        <td class="row-actions">
                            @if ($owner && $mine)<a class="button small" href="#edit-{{ $expense->id }}">Edit</a>@endif
                            @if ($mine && $expense->amount_minor > $expense->paid_minor)<a class="button small" href="#pay-{{ $expense->id }}">Mark paid</a>@endif
                            @if ($owner && $expense->status === 'active' && ! $isManaged)@unless (in_array($day, $closedDays, true))<a class="button small danger" href="#delete-{{ $expense->id }}">Delete</a>@else<small>Day closed</small>@endunless @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8">No expenses in this period.</td></tr>
                @endforelse
            </tbody>
        </table></div>
    </section>
    <section>
        <h2>Expenses by category</h2>
        @forelse ($byCategory as $name => $sum)
            <div class="exp-bar"><span>{{ $name }}</span><progress max="{{ max($byCategory) }}" value="{{ $sum }}"></progress><b>{{ $m($sum) }}</b></div>
        @empty
            <p>Nothing to group in this period.</p>
        @endforelse
        <p class="exp-note">The categories add up to Total expense ({{ $m($total) }}). Changing only a category never moves money.</p>
        @if ($owner)
            <form method="POST" class="exp-newcat" action="{{ route('staff.reports.expenses.category', $counter->branch) }}">
                @csrf
                <label>New category <input name="category_name" maxlength="40" required></label><button type="submit" class="small">Add category</button>
            </form>
        @endif
    </section>
    @if ($counter->can('reports.expenses'))
        <section id="add-expense">
            <h2>Add expense</h2>
            <form method="POST" class="form-grid" data-expense-form action="{{ route('staff.reports.expenses.store', $counter->branch) }}">
                @csrf
                <input type="hidden" name="key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <label>Expense name <input name="description" maxlength="200" value="{{ old('description') }}" required></label>
                <label>Category <select name="category">@foreach ($categories as $category)<option @selected(old('category') === $category)>{{ $category }}</option>@endforeach</select></label>
                <label>Expense value <input name="amount" inputmode="decimal" maxlength="12" value="{{ old('amount') }}" required></label>
                <label>Paid amount (0 = not paid yet) <input name="paid" inputmode="decimal" maxlength="12" value="{{ old('paid', '0') }}"></label>
                <label>Expense date <input type="date" name="expense_date" value="{{ old('expense_date', $today) }}" max="{{ $today }}" @readonly(! $owner) required></label>
                <label>Payment date <input type="date" name="payment_date" value="{{ old('payment_date', $today) }}" max="{{ $today }}" @readonly(! $owner)></label>
                <label>Paid by
                    <select name="method">
                        <option value="cash">Cash from the till</option>
                        @foreach ($counter->methods() as $code)@unless ($code === 'cash')<option value="{{ $code }}">{{ \App\Domain\Pos\Counter::METHODS[$code] }}</option>@endunless @endforeach
                        <option value="none">Not from the till (paid elsewhere or not paid yet)</option>
                    </select>
                </label>
                <label>Reference (optional) <input name="reference" maxlength="120"></label>
                <p class="wide exp-live" data-live>Unpaid and status are worked out for you.</p>
                <div class="wide"><button type="submit">Save expense</button></div>
            </form>
        </section>
    @endif
    @foreach ($list as $expense)
        @php($day = substr($expense->expense_date, 0, 10))
        @php($isManaged = in_array((int) $expense->id, $managed, true))
        @continue($expense->status !== 'active' || $isManaged)
        @if ($owner)
            <div class="modal" id="edit-{{ $expense->id }}">
                <a class="modal-backdrop" href="#" aria-label="Close"></a>
                <div class="modal-box" role="dialog" aria-label="Edit expense">
                    <div class="modal-head"><h2>Edit expense</h2><a class="modal-close" href="#" aria-label="Close">×</a></div>
                    <form method="POST" class="form-grid" data-expense-form action="{{ route('staff.reports.expenses.update', [$counter->branch, $expense->id]) }}">
                        @csrf
                        <input type="hidden" name="version" value="{{ $expense->version }}">
                        <label>Expense name <input name="description" value="{{ $expense->description }}" maxlength="200" required></label>
                        <label>Category <select name="category">@foreach ($categories as $category)<option @selected($category === $expense->category)>{{ $category }}</option>@endforeach</select></label>
                        <label>Expense value <input name="amount" value="{{ $m($expense->amount_minor) }}" inputmode="decimal" required></label>
                        <label>Paid amount so far <input name="paid" value="{{ $m($expense->paid_minor) }}" inputmode="decimal"></label>
                        <label>Expense date <input type="date" name="expense_date" value="{{ $day }}" max="{{ $today }}" required></label>
                        <label>Payment date of this change <input type="date" name="payment_date" value="{{ $today }}" max="{{ $today }}"></label>
                        <label class="wide">Reference <input name="reference" value="{{ $expense->reference }}" maxlength="120"></label>
                        @if (in_array($day, $closedDays, true))<p class="wide sandbox">This day is closed. The change is allowed and is kept in the audit trail.</p>@endif
                        <p class="wide exp-live" data-live></p>
                        <div class="wide modal-actions"><a class="button" href="#">Cancel</a><button type="submit">Save expense</button></div>
                    </form>
                </div>
            </div>
            @unless (in_array($day, $closedDays, true))
                <div class="modal" id="delete-{{ $expense->id }}">
                    <a class="modal-backdrop" href="#" aria-label="Close"></a>
                    <div class="modal-box" role="dialog" aria-label="Delete expense">
                        <div class="modal-head"><h2>Delete this expense?</h2><a class="modal-close" href="#" aria-label="Close">×</a></div>
                        <p><b>{{ $expense->description }}</b> · {{ $day }} · {{ $m($expense->amount_minor) }} (paid {{ $m($expense->paid_minor) }})</p>
                        <p>It will be deleted for good and cannot be brought back. Expense totals drop by {{ $m($expense->amount_minor) }}@if ($expense->pay_method === 'cash' && $expense->paid_minor > 0), and the cash paid for it is taken out of the till figures, so expected cash in Cash checking goes up by {{ $m($expense->paid_minor) }}@endif. Sales and sales VAT are not touched. Only a short note (who, when, which expense) stays in the audit log.</p>
                        <form method="POST" action="{{ route('staff.reports.expenses.delete', [$counter->branch, $expense->id]) }}">
                            @csrf
                            <div class="modal-actions"><a class="button" href="#">Cancel</a><button type="submit" class="danger">Delete for good</button></div>
                        </form>
                    </div>
                </div>
            @endunless
        @endif
        @if ($counter->can('reports.expenses') && ($owner || $day === $today) && $expense->amount_minor > $expense->paid_minor)
            <div class="modal" id="pay-{{ $expense->id }}">
                <a class="modal-backdrop" href="#" aria-label="Close"></a>
                <div class="modal-box" role="dialog" aria-label="Mark paid">
                    <div class="modal-head"><h2>Mark paid</h2><a class="modal-close" href="#" aria-label="Close">×</a></div>
                    <p><b>{{ $expense->description }}</b>: the remaining {{ $m($expense->amount_minor - $expense->paid_minor) }} is posted today. Earlier payments stay on their own dates.</p>
                    <form method="POST" action="{{ route('staff.reports.expenses.pay', [$counter->branch, $expense->id]) }}">
                        @csrf
                        <input type="hidden" name="version" value="{{ $expense->version }}">
                        <label>Paid by
                            <select name="method">
                                <option value="cash" @selected(($expense->pay_method ?? 'cash') === 'cash')>Cash from the till</option>
                                @foreach ($counter->methods() as $code)@unless ($code === 'cash')<option value="{{ $code }}" @selected($expense->pay_method === $code)>{{ \App\Domain\Pos\Counter::METHODS[$code] }}</option>@endunless @endforeach
                                <option value="none">Not from the till</option>
                            </select>
                        </label>
                        <div class="modal-actions"><a class="button" href="#">Cancel</a><button type="submit">Mark paid</button></div>
                    </form>
                </div>
            </div>
        @endif
    @endforeach
    @include('pos.pages', ['pages' => $list])
    <script src="{{ asset('expenses.js') }}?v={{ @filemtime(public_path('expenses.js')) }}" defer></script>
@endsection
