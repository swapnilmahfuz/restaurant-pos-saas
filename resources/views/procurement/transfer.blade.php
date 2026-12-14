@extends('layout')
@section('title', 'Transfer TR-'.$transfer->id)
@section('content')
    @include('procurement.nav')
    <h2>TR-{{ $transfer->id }} <small>{{ ucfirst($transfer->status) }}</small></h2>
    <p>{{ $branches[$transfer->from_branch_id] }} → {{ $branches[$transfer->to_branch_id] }}@if ($transfer->note) · {{ $transfer->note }}@endif</p>
    @php($receiving = $transfer->status === 'sent' && (int) $transfer->to_branch_id === $counter->branch->id && $counter->can('procurement.transfer'))
    <form method="POST" action="{{ route('staff.procurement.transfer.step', [$counter->branch, $transfer->id, 'receive']) }}">@csrf
        <ul>
            @foreach ($lines as $line)
                <li>{{ $line->ingredient }} · sent {{ \App\Domain\Inventory\Units::show((int) $line->sent_milli, $line->base_unit) }}
                    @if ($transfer->status === 'received') · received {{ \App\Domain\Inventory\Units::show((int) $line->received_milli, $line->base_unit) }}@if ($line->loss_milli > 0) <strong>· transfer loss {{ \App\Domain\Inventory\Units::show((int) $line->loss_milli, $line->base_unit) }} ({{ \App\Domain\Pos\Money::display((int) $line->loss_minor) }})</strong>@endif @endif
                    @if ($receiving) · counted <input name="counted[{{ $line->ingredient_id }}][quantity]" value="{{ rtrim(rtrim(number_format($line->sent_milli / 1000, 3, '.', ''), '0'), '.') }}" inputmode="decimal" aria-label="Counted {{ $line->ingredient }}"><input type="hidden" name="counted[{{ $line->ingredient_id }}][unit]" value="{{ $line->base_unit }}">@endif</li>
            @endforeach
        </ul>
        @if ($receiving)<button type="submit">Confirm what arrived</button>@endif
    </form>
    @if ($transfer->status === 'sent' && (int) $transfer->from_branch_id === $counter->branch->id && $counter->can('procurement.transfer'))
        <form method="POST" action="{{ route('staff.procurement.transfer.step', [$counter->branch, $transfer->id, 'cancel']) }}">@csrf<label>Reason <input name="reason" maxlength="250" required></label><button type="submit">Cancel and take the stock back</button></form>
    @endif
@endsection
