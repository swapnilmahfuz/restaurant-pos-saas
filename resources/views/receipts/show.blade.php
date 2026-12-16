@extends('guest.layout')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/pos-slips.css') }}?v={{ @filemtime(public_path('css/pos-slips.css')) }}">
@endpush
@section('title', ($data['kind'] === 'slip' ? 'Payment slip' : 'Receipt').' · Order #'.($data['orders']->first()->order_ref ?? $data['bill']->id))
@section('content')
    <div class="receipt receipt-a4">@include('receipts.body', ['logoUrl' => route('receipt.logo', $token)])</div>
    <p><a href="{{ route('receipt.download', $token) }}">Download PDF</a></p>
@endsection
