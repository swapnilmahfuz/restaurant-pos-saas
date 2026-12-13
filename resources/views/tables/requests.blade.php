@extends('layout')
@section('title', 'Guest requests · '.$counter->branch->name)
@section('content')
    @include('tables.navigation')
    <p>A request is not an order. Go to the table, check the guests, then accept. @if ($counter->branch->pos_billing_mode === 'pay_first')This branch is Pay First: accepting means taking payment at the counter.@endif</p>
    @forelse ($list as $request)
        <section>
            <h3>Table {{ $tables[$request->table_id] ?? '?' }} · {{ ucfirst($request->status) }}</h3>
            <p>{{ \Illuminate\Support\Carbon::parse($request->created_at)->timezone('Asia/Dhaka')->format('d M H:i') }}@if ($request->note) · Note: {{ $request->note }}@endif</p>
            @if ($request->customer_name || $request->customer_phone)<p>Guest left: {{ $request->customer_name }} {{ $request->customer_phone }}@if ($request->marketing_consent) · agreed to offers @endif</p>@endif
            <ul>
                @foreach ($lines[$request->id] ?? [] as $line)
                    <li>{{ $line->quantity }} × {{ $line->product_name }} ({{ \App\Domain\Pos\Money::display((int) $line->unit_price_minor) }})@if ($line->note) — {{ $line->note }}@endif</li>
                @endforeach
            </ul>
            @if ($request->status === 'pending')
                @if (! $request->verified_by)
                    <form method="POST" action="{{ route('staff.tables.verify', [$counter->branch, $request->id]) }}">@csrf<button type="submit">I checked at the table</button></form>
                @elseif ($counter->branch->pos_billing_mode === 'pay_first')
                    @if ($counter->can('pos.settle'))
                        <p><a href="{{ route('staff.pos.counter', ['branch' => $counter->branch, 'guest_request' => $request->id]) }}">Take payment and accept</a></p>
                    @endif
                @else
                    <form method="POST" action="{{ route('staff.tables.accept', [$counter->branch, $request->id]) }}">@csrf<button type="submit">Accept and send to kitchen (pay later)</button></form>
                @endif
                <form method="POST" action="{{ route('staff.tables.reject', [$counter->branch, $request->id]) }}">
                    @csrf
                    <label>Reason (optional) <input name="reason" maxlength="250"></label>
                    <button type="submit">Reject</button>
                </form>
            @elseif ($request->decision_reason)
                <p>Reason: {{ $request->decision_reason }}</p>
            @endif
        </section>
    @empty
        <p>No guest requests.</p>
    @endforelse
    @include('pos.pages', ['pages' => $list])
@endsection
