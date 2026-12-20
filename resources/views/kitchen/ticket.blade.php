@extends('layout')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/pos-slips.css') }}?v={{ @filemtime(public_path('css/pos-slips.css')) }}">
@endpush
@section('title', 'Kitchen ticket #'.$ticket->order_ref)
@section('content')
    <p class="no-print"><button type="button" data-print>Print</button> <a href="{{ route('staff.kitchen.index', $counter->branch) }}">Back to the board</a></p>
    @include('kitchen.slip', ['ticket' => $ticket, 'counter' => $counter, 'duplicate' => $duplicate])
    <script src="{{ asset('print.js') }}?v={{ @filemtime(public_path('print.js')) }}" defer></script>
@endsection
