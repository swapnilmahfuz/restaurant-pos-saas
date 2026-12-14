@extends('guest.layout')
@section('title', ($data['kind'] === 'slip' ? 'Payment slip' : 'Receipt').' · Bill #'.$data['bill']->id)
@section('content')
    <div class="receipt receipt-a4">@include('receipts.body', ['logoUrl' => route('receipt.logo', $token)])</div>
    <p><a href="{{ route('receipt.download', $token) }}">Download PDF</a></p>
@endsection
