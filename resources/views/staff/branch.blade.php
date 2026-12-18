@extends('layout')
@section('title', $branch->name)
@section('content')
    <p><a href="{{ route('staff.home') }}">{{ $restaurant->name }} branches</a></p>
    <h2>Licensed modules</h2>
    <ul>
        @forelse ($modules as $module)
            <li>
                @if ($module->code === 'pos' && in_array(auth('staff')->user()->role, \App\Domain\Pos\Counter::ROLES, true))
                    <a href="{{ route('staff.pos.counter', $branch) }}">{{ $module->name }}</a>
                @elseif ($module->code === 'kitchen' && in_array(auth('staff')->user()->role, ['owner', 'manager', 'cashier', 'chef'], true))
                    <a href="{{ route('staff.kitchen.index', $branch) }}">{{ $module->name }}</a>
                @elseif ($module->code === 'reports' && in_array(auth('staff')->user()->role, ['owner', 'manager'], true) && $modules->contains('code', 'pos'))
                    <a href="{{ route('staff.reports.dashboard', $branch) }}">{{ $module->name }}</a>
                @elseif ($module->code === 'crm' && in_array(auth('staff')->user()->role, ['owner', 'manager', 'cashier'], true) && $modules->contains('code', 'pos'))
                    <a href="{{ route('staff.crm.index', $branch) }}">{{ $module->name }}</a>
                @elseif ($module->code === 'inventory' && in_array(auth('staff')->user()->role, ['owner', 'manager', 'chef', 'procurement'], true))
                    <a href="{{ route('staff.inventory.index', $branch) }}">{{ $module->name }}</a>
                @elseif ($module->code === 'procurement' && in_array(auth('staff')->user()->role, ['owner', 'manager', 'procurement'], true))
                    <a href="{{ route('staff.procurement.index', $branch) }}">{{ $module->name }}</a>
                @elseif ($module->code === 'payroll' && in_array(auth('staff')->user()->role, ['owner', 'manager', 'hr'], true))
                    <a href="{{ route('staff.payroll.index', $branch) }}">{{ $module->name }}</a>
                @elseif ($module->code === 'delivery' && in_array(auth('staff')->user()->role, \App\Domain\Pos\Counter::ROLES, true) && $modules->contains('code', 'pos'))
                    <a href="{{ route('staff.delivery.index', $branch) }}">{{ $module->name }}</a>
                @elseif ($module->code === 'operations' && auth('staff')->user()->role === 'owner')
                    <a href="{{ route('staff.integrations.index', $branch) }}">{{ $module->name }}</a>
                @elseif ($module->code === 'reservations' && in_array(auth('staff')->user()->role, [...\App\Domain\Pos\Counter::ROLES, 'waiter'], true) && $modules->contains('code', 'pos'))
                    <a href="{{ route('staff.reservations.index', $branch) }}">{{ $module->name }}</a>
                @elseif ($module->code === 'tables' && in_array(auth('staff')->user()->role, [...\App\Domain\Pos\Counter::ROLES, 'waiter'], true) && $modules->contains('code', 'pos'))
                    <a href="{{ route('staff.tables.index', $branch) }}">{{ $module->name }}</a>
                @else
                    <a href="{{ route('staff.branches.module', [$branch, $module->code]) }}">{{ $module->name }}</a>
                @endif
            </li>
        @empty
            <li>No modules are available for this account and branch.</li>
        @endforelse
    </ul>
@endsection
