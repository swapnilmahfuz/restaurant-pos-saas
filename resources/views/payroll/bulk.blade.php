@extends('layout')
@section('title', 'Bulk upload employees')
@section('content')
    @include('payroll.nav')
    <div class="hr-bar"><div><h2 class="sr-only">Bulk upload employees</h2><p>Add many employees at once from a spreadsheet.</p></div><a class="hr-btn g" href="{{ route('staff.payroll.index', $counter->branch) }}">← Back to list</a></div>
    <div class="hr-card"><h3>1. Download the template</h3>
        <p>Fill one employee per row and keep the first row as it is. ID codes are made for you. Save as CSV (Excel can do this).</p>
        <p><a class="hr-btn o" href="{{ route('staff.payroll.bulk.template', $counter->branch) }}">↓ Template (CSV, opens in Excel)</a></p>
        <table class="hr-table"><thead><tr><th>Column</th><th>Rule</th></tr></thead><tbody>
            <tr><td>Full name *</td><td>Required</td></tr><tr><td>NID or birth reg. no *</td><td>Required, 10, 13 or 17 digits, not used by another employee</td></tr><tr><td>Gross salary *</td><td>Required, a number</td></tr>
            <tr><td>Designation, Father, Mother, Address, Phone</td><td>Text</td></tr><tr><td>Blood group</td><td>A+ A- B+ B- AB+ AB- O+ O-</td></tr><tr><td>Joining date</td><td>YYYY-MM-DD (blank means today)</td></tr>
        </tbody></table>
        <p class="hint">Pictures cannot be uploaded in bulk. Add a picture later by editing the employee.</p>
    </div>
    <div class="hr-card"><h3>2. Upload the filled file</h3>
        <form method="POST" enctype="multipart/form-data" action="{{ route('staff.payroll.bulk.check', $counter->branch) }}" class="hr-tools">@csrf
            <input type="file" name="file" accept=".csv,text/csv" required aria-label="Filled template (CSV)"><button type="submit">Check the file</button>
        </form>
        @if ($checked)
            @php($ready = collect($checked)->filter(fn ($c) => ! $c['errors'])->count())
            <p class="hr-note {{ $ready === count($checked) ? '' : 'warn' }}"><b>{{ $ready }}</b> of {{ count($checked) }} rows are ready.@if ($ready < count($checked)) Rows with a problem are skipped. Fix them in the file and upload again, or import the ready rows now.@endif</p>
            <table class="hr-table"><thead><tr><th>#</th><th>Name</th><th>NID</th><th class="r">Gross</th><th>Check</th></tr></thead><tbody>
                @foreach ($checked as $i => $c)
                    <tr><td>{{ $i + 1 }}</td><td>{{ $c['row'][0] ?: '—' }}</td><td>{{ $c['row'][3] ?: '—' }}</td><td class="r">{{ \App\Domain\Payroll\Salary::visible($counter) ? ($c['row'][2] ?: '—') : '••••' }}</td><td>@if ($c['errors'])<span class="hr-pill warn">{{ implode(', ', $c['errors']) }}</span>@else<span class="hr-pill ok">Ready</span>@endif</td></tr>
                @endforeach
            </tbody></table>
            @if ($ready)
                <form method="POST" action="{{ route('staff.payroll.bulk.confirm', $counter->branch) }}">@csrf<p><button type="submit">Import {{ $ready }} employee{{ $ready === 1 ? '' : 's' }}</button> @unless (\App\Domain\Payroll\Salary::visible($counter))<small>You will be asked for the salary password first.</small>@endunless</p></form>
            @endif
        @endif
    </div>
@endsection
