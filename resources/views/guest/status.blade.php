@extends('guest.layout')
@section('title', 'Table '.$table->code.' · Your order')
@if ($record->status === 'pending')
    @push('head')<meta http-equiv="refresh" content="15">@endpush
@endif
@section('guesthead')@include('guest._head')@endsection
@section('content')
    <div class="gu-page">
        <section class="gu-done gu-{{ $record->status }}" role="status">
            <span class="gu-ring" aria-hidden="true">{{ $record->status === 'pending' ? '⏳' : ($record->status === 'accepted' ? '✅' : '🙏') }}</span>
            @if ($record->status === 'pending')
                <h1>Order placed!</h1>
                <p>Please wait at your table. A staff member will come to check and confirm it. Nothing is charged yet. This page updates by itself.</p>
            @elseif ($record->status === 'accepted')
                <h1>Order confirmed</h1>
                <p>The staff accepted your order. It is being prepared.</p>
            @else
                <h1>Order not accepted</h1>
                <p>The staff could not accept this order. Please speak to them at your table.</p>
            @endif
        </section>
        <ol class="gu-steps" aria-label="Progress">
            <li class="on">Placed</li>
            <li @class(['on' => $record->status === 'accepted'])>Confirmed</li>
        </ol>
        <section class="gu-card">
            <h2>Your order</h2>
            @foreach ($lines as $line)
                <div class="gu-line"><div class="gu-n"><b>{{ $line->quantity }} × {{ $line->product_name }}</b>@if ($line->note)<small>{{ $line->note }}</small>@endif</div></div>
            @endforeach
            <div class="gu-sum"><span>Estimated total</span><b>Tk {{ $total }}</b></div>
            <small class="gu-hint">The final amount is confirmed by the staff.</small>
        </section>
        <div class="gu-actions"><a class="gu-back" href="{{ route('guest.table', $token) }}">← Back to the menu</a></div>
    </div>
@endsection
