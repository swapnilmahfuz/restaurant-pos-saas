@extends('layout')
@section('title', 'Printing')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/cash.css') }}?v={{ @filemtime(public_path('css/cash.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/settings.css') }}?v={{ @filemtime(public_path('css/settings.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/pos-slips.css') }}?v={{ @filemtime(public_path('css/pos-slips.css')) }}">
    <script src="{{ asset('slip-size.js') }}?v={{ @filemtime(public_path('slip-size.js')) }}" defer></script>
@endpush
@section('content')
    <div class="set-page">
    @if (session('status'))<p role="status" class="set-flash">{{ session('status') }}</p>@endif
    <p class="set-lead">What prints, and on which paper. The logo is shared by all branches; the rest applies to this branch.</p>
        <form method="POST" action="{{ route('staff.pos.settings', $counter->branch) }}">
            @csrf
                <input type="hidden" name="mode" value="{{ $counter->branch->pos_billing_mode }}">
                @foreach ($counter->methods() as $method)<input type="hidden" name="methods[]" value="{{ $method }}">@endforeach
            <div class="set-card"><h2>Slips</h2>
                <label>Kitchen tickets
                    <select name="kitchen_output">
                        @foreach (['kds' => 'Kitchen display only', 'print' => 'Printed tickets only', 'both' => 'Display and printed tickets'] as $code => $label)
                            <option value="{{ $code }}" @selected($counter->branch->kitchen_output === $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Money receipt
                    <select name="receipt_mode">
                        @foreach (['printed' => 'Printed only', 'digital' => 'Digital link only', 'hybrid' => 'Printed and digital link'] as $code => $label)
                            <option value="{{ $code }}" @selected($counter->branch->receipt_mode === $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Thermal paper width
                    <select name="receipt_width">
                        <option value="80" @selected($counter->branch->receipt_width === 80)>80 mm</option>
                        <option value="58" @selected($counter->branch->receipt_width === 58)>58 mm</option>
                    </select>
                </label>
            </div>
            <button class="set-save">Save printing</button>
        </form>
        @include('pos.settings._slip-size')
        <div class="set-card" id="layout"><h2>Receipt layout</h2>
            <p class="hint">The logo is shared by all branches. The texts and the rounding apply to {{ $counter->branch->name }}.</p>
            <form method="POST" action="{{ route('staff.pos.layout', $counter->branch) }}" enctype="multipart/form-data">
                @csrf
                <label class="option"><input type="hidden" name="show_logo" value="0"><input type="checkbox" name="show_logo" value="1" @checked($counter->branch->receipt_show_logo)> Show the logo on receipts</label>
                @if ($logo)
                    <p class="hint">A logo is saved for this restaurant.</p>
                    <label class="option"><input type="checkbox" name="remove_logo" value="1"> Remove the current logo</label>
                @endif
                <label>Upload a logo (JPG, PNG or WebP, up to 3 MB) <input type="file" name="logo" accept="image/png,image/jpeg,image/webp"></label>
                <label>Header message (optional, under the restaurant name) <input name="receipt_header" maxlength="120" value="{{ $counter->branch->receipt_header }}"></label>
                <label>Footer message (optional) <input name="receipt_footer" maxlength="120" value="{{ $counter->branch->receipt_footer }}"></label>
                <label class="option"><input type="hidden" name="round_to_taka" value="0"><input type="checkbox" name="round_to_taka" value="1" @checked($counter->branch->round_to_taka)> Round each order total to the nearest whole taka (a Rounding line shows on the bill)</label>
                <button class="set-save">Save layout</button>
            </form>
        </div>
    </div>
@endsection
