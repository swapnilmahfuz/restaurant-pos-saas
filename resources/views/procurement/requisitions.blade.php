@extends('layout')
@section('title', 'Requisitions')
@section('content')
    @include('procurement.nav')
    <ul>
        @forelse ($list as $r)
            <li><a href="{{ route('staff.procurement.requisition', [$counter->branch, $r->id]) }}">Requisition {{ $r->id }}</a> · {{ ucfirst($r->status) }} · {{ $r->created_at }}</li>
        @empty
            <li>None yet.</li>
        @endforelse
    </ul>
    @if ($counter->can('procurement.request'))
        <form method="POST" action="{{ route('staff.procurement.requisitions.store', $counter->branch) }}">@csrf
            <label>Note <input name="note" maxlength="250"></label><button type="submit">Start an empty requisition</button></form>
    @endif
@endsection
