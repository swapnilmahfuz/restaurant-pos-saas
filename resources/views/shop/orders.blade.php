@extends('shop.layout')
@section('title', 'My orders')
@section('content')
    @php($labels = ['pending' => 'Checking', 'preparing' => 'Being cooked', 'ontheway' => 'On the way', 'delivered' => 'Delivered', 'declined' => 'Not accepted'])
    <p>{{ $customer->name }} · {{ $customer->phone }}</p>
    <ul class="shop-orders">
        @forelse ($rows as $row)
            <li><a href="{{ route('shop.order', $row->id) }}"><strong>{{ $row->restaurant_name }}</strong> · {{ $row->branch_name }}</a> — {{ $labels[\App\Domain\Delivery\Delivery::stage($row)] }} <small>{{ \Illuminate\Support\Carbon::parse($row->created_at, 'UTC')->timezone('Asia/Dhaka')->format('d M, h:i A') }}</small></li>
        @empty
            <li>You have not ordered yet.</li>
        @endforelse
    </ul>
@endsection
