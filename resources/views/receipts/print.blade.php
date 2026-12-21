@extends('layout')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/pos-slips.css') }}?v={{ @filemtime(public_path('css/pos-slips.css')) }}">
@endpush
@section('title', ($data['kind'] === 'slip' ? 'Payment slip' : 'Receipt').' · Order #'.($data['orders']->first()->order_ref ?? $data['bill']->id))
@section('content')
    <p class="no-print">
        <button type="button" data-print>Print</button>
        <a href="{{ route('staff.pos.bill', [$counter->branch, $data['bill']->id]) }}">Back to the bill</a>
        · Paper: <a href="{{ route('staff.pos.receipt', [$counter->branch, $data['bill']->id, 'width' => 58]) }}">58 mm</a>
        <a href="{{ route('staff.pos.receipt', [$counter->branch, $data['bill']->id, 'width' => 80]) }}">80 mm</a>
    </p>
    <div class="receipt receipt-{{ $width }} {{ \App\Domain\Pos\SlipSize::receipt($counter->branch) }}">@include('receipts.body', ['logoUrl' => route('staff.pos.logo', $counter->branch), 'duplicate' => $duplicate])</div>
    <script src="{{ asset('print.js') }}?v={{ @filemtime(public_path('print.js')) }}" defer></script>
@endsection
