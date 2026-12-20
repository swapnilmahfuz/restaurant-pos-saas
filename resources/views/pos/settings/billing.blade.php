@extends('layout')
@section('title', 'Billing')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/cash.css') }}?v={{ @filemtime(public_path('css/cash.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/settings.css') }}?v={{ @filemtime(public_path('css/settings.css')) }}">
@endpush
@section('content')
    <div class="set-page">
    @if (session('status'))<p role="status" class="set-flash">{{ session('status') }}</p>@endif
    <p class="set-lead">How orders are taken and paid at this branch.</p>
        <form method="POST" action="{{ route('staff.pos.settings', $counter->branch) }}">
            @csrf
            <div class="set-card"><h2>Order flow</h2>
                <input type="hidden" name="mode" value="pay_later">
                <label class="option"><input type="checkbox" name="mode" value="pay_first" @checked($counter->branch->pos_billing_mode === 'pay_first')> <strong>Pay first</strong> — the customer pays at the counter before the food is made and gets a token number</label>
                <p class="hint">Ticked: Pay First. The token is given to the customer with the receipt, shown on the kitchen and ready screens, and used to hand over the food. Unticked: Pay Later (table service); the customer pays at the end of the visit and the token field is not shown in the order window.</p>
                <label>Business day starts at (Asia/Dhaka)
                    <input type="time" name="cutoff" value="{{ $counter->branch->business_day_cutoff }}" required>
                </label>
                <p class="hint">Order numbers restart at 1 at this time each day.</p>
            </div>
                <div class="set-card"><h2>Payment methods</h2><div class="set-checks">
                    @foreach (\App\Domain\Pos\Counter::METHODS as $code => $label)
                        <label class="option"><input name="methods[]" type="checkbox" value="{{ $code }}" @checked(in_array($code, $counter->methods(), true))> {{ $label }}</label>
                    @endforeach
                </div></div>
                <div class="set-card"><h2>Cash checking</h2>
                    <input type="hidden" name="cash_settings" value="1">
                    <label class="option"><input type="checkbox" name="shifts_enabled" value="1" @checked($counter->branch->shifts_enabled)> Check cash shift by shift (otherwise one check for the whole business day)</label>
                    @php($rows = array_pad(array_values((array) $counter->branch->shifts), 4, ['name' => '', 'start' => '', 'end' => '']))
                    @for ($i = 0; $i < 4; $i++)
                        <div class="shift-row">
                            <label>Shift {{ $i + 1 }} name <input name="shift_name[]" maxlength="40" value="{{ old('shift_name.'.$i, $rows[$i]['name']) }}"></label>
                            <label>From <input type="time" name="shift_start[]" value="{{ old('shift_start.'.$i, $rows[$i]['start']) }}"></label>
                            <label>To <input type="time" name="shift_end[]" value="{{ old('shift_end.'.$i, $rows[$i]['end']) }}"></label>
                        </div>
                    @endfor
                    <p><small>Two to four shifts, in order, not overlapping, inside the business day. Sales and expenses are split by the time they were recorded. Leave unused rows empty.</small></p>
                    @error('shift_name')<p class="err" role="alert">{{ $message }}</p>@enderror
                    <label>Cash difference tolerance (৳) <input name="cash_tolerance" inputmode="decimal" maxlength="10" value="{{ number_format($counter->branch->cash_tolerance_minor / 100, 2, '.', '') }}"></label>
                    <p><small>A difference up to this amount shows as "Within tolerance" and needs no explanation.</small></p>
                </div>
            <button class="set-save">Save billing</button>
        </form>
    </div>
@endsection
