@extends('guest.layout')
@section('title', 'Table '.$table->code.' · Your request')
@if ($record->status === 'pending')
    @push('head')<meta http-equiv="refresh" content="15">@endpush
@endif
@section('content')
    @if ($record->status === 'pending')
        <p role="status">Waiting for the staff. They will come to your table to check and confirm it. Nothing is ordered or charged yet.</p>
    @elseif ($record->status === 'accepted')
        <p role="status">The staff accepted your request. Your order is being prepared.</p>
    @else
        <p role="status">The staff could not accept this request. Please speak to them.</p>
    @endif
    <ul>
        @foreach ($lines as $line)
            <li>{{ $line->quantity }} × {{ $line->product_name }}@if ($line->note) ({{ $line->note }})@endif</li>
        @endforeach
    </ul>
    <p>Estimated total {{ $total }}. The final amount is confirmed by the staff.</p>
    <p><a href="{{ route('guest.table', $token) }}">Back to the menu</a></p>
@endsection
