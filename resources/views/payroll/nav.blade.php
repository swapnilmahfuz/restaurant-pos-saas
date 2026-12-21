@push('head')
    <link rel="stylesheet" href="{{ asset('css/hr.css') }}?v={{ @filemtime(public_path('css/hr.css')) }}">
    <script src="{{ asset('hr.js') }}?v={{ @filemtime(public_path('hr.js')) }}" defer></script>
@endpush
@if (session('status'))<p role="status" class="set-flash">{{ session('status') }}</p>@endif
@if ($errors->any())<p role="alert" class="hr-note warn">{{ $errors->first() }}</p>@endif
@if ($counter->staff->restaurant->tenant_type !== 'production')
    <p class="sandbox" role="status">Sandbox · HR data here is test data.</p>
@endif
@if (\App\Domain\Payroll\Salary::allowed($counter))
    @php($salaryOpen = \App\Domain\Payroll\Salary::open($counter))
    <div class="hr-lockchip {{ $salaryOpen ? 'open' : 'shut' }}" @if ($salaryOpen) data-lock-left="{{ \App\Domain\Payroll\Salary::left() + 1 }}" @endif>
        <span data-lock-text>{{ $salaryOpen ? 'Salary unlocked · locks in '.intdiv(\App\Domain\Payroll\Salary::left(), 60).':'.str_pad((string) (\App\Domain\Payroll\Salary::left() % 60), 2, '0', STR_PAD_LEFT) : 'Salary locked' }}</span>
        @if ($salaryOpen)
            <form method="POST" action="{{ route('staff.payroll.lock.now', $counter->branch) }}">@csrf<button type="submit">Lock now</button></form>
        @else
            <a href="{{ route('staff.payroll.lock', $counter->branch) }}">Unlock</a>
        @endif
    </div>
@endif
