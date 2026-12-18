@extends('shop.layout')
@section('title', $row->restaurant_name)
@push('head')
    @if (! in_array($stage, ['delivered', 'declined'], true))<meta http-equiv="refresh" content="10">@endif
@endpush
@section('content')
    @php($headline = ['pending' => 'Restaurant is checking your order', 'preparing' => 'Preparing your food', 'ontheway' => 'Rider is on the way', 'delivered' => 'Delivered', 'declined' => 'The restaurant could not accept this order'][$stage])
    <section class="sa">
        @if ($stage !== 'declined')
            <div class="sa-art" aria-hidden="true">@include('shop.art.'.($stage === 'pending' ? 'pending' : $stage))</div>
        @endif
        <h2 role="status" aria-live="polite" class="sa-title">{{ $headline }}</h2>
        @if ($stage === 'declined' && $row->decision_reason)<p>Reason: {{ $row->decision_reason }}</p>@endif
        @if ($stage === 'ontheway' && $row->rider_name)<p>Your rider: <strong>{{ $row->rider_name }}</strong> · <a href="tel:{{ $row->rider_phone }}">{{ $row->rider_phone }}</a></p>@endif
    </section>
    <p>{{ $row->branch_name }} · {{ \Illuminate\Support\Carbon::parse($row->created_at, 'UTC')->timezone('Asia/Dhaka')->format('d M, h:i A') }}</p>
    <ul>
        @foreach ($lines as $line)<li>{{ $line->quantity }} × {{ $line->product_name }}</li>@endforeach
        <li>Delivery charge: {{ \App\Domain\Pos\Money::display((int) $row->delivery_charge_minor) }}</li>
    </ul>
    <p><strong>Total: {{ \App\Domain\Pos\Money::display($total) }}</strong> · cash on delivery</p>
    <p>{{ $row->address }}</p>
    <p><a href="{{ route('shop.orders') }}">All my orders</a></p>
@endsection
