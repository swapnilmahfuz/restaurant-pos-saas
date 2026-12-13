@extends('layout')
@section('title', 'Excel reports')
@section('content')
    @include('reports.nav')
    <form method="GET" class="filters">
        <label>From <input type="date" name="from" value="{{ $from }}" required></label>
        <label>To <input type="date" name="to" value="{{ $to }}" required></label>
        @if ($counter->staff->role === 'owner')<label class="option"><input type="checkbox" name="all" value="1" @checked($all)> All my branches</label>@endif
        <button type="submit">Set period</button>
    </form>
    <ul>
        @foreach ($types as $code => $name)
            <li><a href="{{ route('staff.reports.download', ['branch' => $counter->branch, 'type' => $code, 'from' => $from, 'to' => $to] + ($all ? ['all' => 1] : [])) }}">{{ $name }} (.xlsx)</a></li>
        @endforeach
    </ul>
    <p><small>Reservations and payroll reports arrive with their own phases.</small></p>
@endsection
