@extends('layout')
@section('title', 'Advances')
@section('content')
    @include('payroll.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    <div class="hr-bar"><div><h2 class="sr-only">Advance salary</h2><p>Money given before payday. It is recovered from the next salary sheets.</p></div></div>
    <div class="hr-split">
        <div class="hr-card"><h3>Give an advance</h3>
            @if ($counter->can('payroll.advances'))
                <form method="POST" action="{{ route('staff.payroll.advances.give', $counter->branch) }}" class="hr-form">@csrf
                    <input type="hidden" name="key" value="{{ Str::uuid() }}">
                    <label class="wide">Employee<input type="search" id="adv-q" placeholder="Search by name or ID" aria-label="Search employee"><select name="employee_id" data-pick="adv-q">@foreach ($employees as $e)<option value="{{ $e->id }}">{{ $e->name }} ({{ $e->code }})</option>@endforeach</select></label>
                    <label>Amount (৳)<input name="amount" inputmode="decimal" required></label><label>Recover over (months)<input type="number" name="months" min="1" max="36" value="1" required></label>
                    <label>Method<select name="method">@foreach ($counter->methods() as $code)<option value="{{ $code }}">{{ $methods[$code] }}</option>@endforeach</select></label><label>Reference (non-cash)<input name="reference" maxlength="120"></label>
                    <label class="wide">Reason<input name="reason" maxlength="250"></label>
                    <p class="wide"><button type="submit">Record advance</button></p>
                </form>
            @else<p>You can see advances but not give them.</p>@endif
        </div>
        <div class="hr-card"><h3>Advances</h3>
            <div class="hr-tools"><input type="search" data-filter="adv-table" placeholder="Search by name or ID" aria-label="Search advances"></div>
            <table class="hr-table" id="adv-table"><thead><tr><th>Employee</th><th class="r">Given</th><th class="r">Per month</th><th class="r">Balance</th></tr></thead><tbody>
                @forelse ($advances as $a)
                    <tr data-search="{{ mb_strtolower($a->name) }}"><td>{{ $a->name }}<br><small>{{ substr($a->given_at, 0, 10) }}</small></td><td class="r">{{ $m((int) $a->amount_minor) }}</td><td class="r">{{ $m((int) ceil($a->amount_minor / $a->months)) }}</td><td class="r"><b>{{ $m((int) $a->amount_minor - (int) $a->recovered_minor) }}</b></td></tr>
                @empty
                    <tr><td colspan="4">No advances.</td></tr>
                @endforelse
            </tbody></table>
        </div>
    </div>
@endsection
