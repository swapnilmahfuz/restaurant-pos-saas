@extends('layout')
@section('title', 'Demo requests')
@section('content')
    @if (session('status'))<p role="status">{{ session('status') }}</p>@endif
    @if ($requests->isEmpty())
        <p>No demo requests yet.</p>
    @else
        <table>
            <thead><tr><th>When</th><th>Name</th><th>Phone</th><th>Restaurant</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @foreach ($requests as $row)
                <tr>
                    <td>{{ $row->created_at }}</td>
                    <td>{{ $row->name }}</td>
                    <td><a href="tel:{{ preg_replace('/[^0-9+]/', '', $row->phone) }}">{{ $row->phone }}</a></td>
                    <td>{{ $row->restaurant_name }}</td>
                    <td><span class="pill {{ $row->status === 'new' ? 'ok' : 'off' }}">{{ $row->status === 'new' ? 'New' : 'Contacted' }}</span></td>
                    <td>@if ($row->status === 'new')
                        <form method="POST" action="{{ route('central.demo-requests.contacted', $row->id) }}">@csrf @method('PATCH')<button type="submit">Mark contacted</button></form>
                    @endif</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
@endsection
