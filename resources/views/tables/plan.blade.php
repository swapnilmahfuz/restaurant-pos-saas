@push('head')<link rel="stylesheet" href="{{ asset('css/floor-plan.css') }}?v={{ @filemtime(public_path('css/floor-plan.css')) }}">@endpush
@php($manage = $counter->can('tables.manage'))
<section aria-labelledby="plan-heading">
    <h2 id="plan-heading">Floor plan @if ($manage)<small><a href="{{ route('staff.tables.index', array_filter(['branch' => $counter->branch, 'area' => $area?->id, 'edit' => $editing ? null : 1])) }}">{{ $editing ? 'Done editing' : 'Edit plan' }}</a></small>@endif</h2>
    @if ($area)
        <nav class="plan-tabs" aria-label="Floors">
            <strong>Floor</strong>
            @foreach ($floors as $each)
                <a href="{{ route('staff.tables.index', array_filter(['branch' => $counter->branch, 'area' => $each->areas->first()?->id, 'edit' => $editing ? 1 : null])) }}" @if ($each->id === $area->floor_id) aria-current="page" @endif>{{ $each->name }}</a>
            @endforeach
        </nav>
        <nav class="plan-tabs" aria-label="Areas">
            <strong>Area</strong>
            @foreach ($floor->areas as $each)
                <a href="{{ route('staff.tables.index', array_filter(['branch' => $counter->branch, 'area' => $each->id, 'edit' => $editing ? 1 : null])) }}" @if ($each->id === $area->id) aria-current="page" @endif>{{ $each->name }}</a>
            @endforeach
        </nav>
        @if ($editing)
            <div class="plan-edit">
                <form method="POST" action="{{ route('staff.tables.floor.add', $counter->branch) }}">@csrf<input type="hidden" name="edit" value="1"><label>New floor <input name="name" maxlength="60" required></label><button type="submit">Add floor</button></form>
                <form method="POST" action="{{ route('staff.tables.area.add', [$counter->branch, $floor->id]) }}">@csrf<input type="hidden" name="edit" value="1"><label>New area on {{ $floor->name }} <input name="name" maxlength="60" required></label><button type="submit">Add area</button></form>
                <form method="POST" action="{{ route('staff.tables.area.remove', [$counter->branch, $area->id]) }}">@csrf<input type="hidden" name="edit" value="1"><button type="submit">Remove area “{{ $area->name }}”</button></form>
                <form method="POST" action="{{ route('staff.tables.floor.remove', [$counter->branch, $floor->id]) }}">@csrf<input type="hidden" name="edit" value="1"><button type="submit">Remove floor “{{ $floor->name }}”</button></form>
            </div>
            <p>Drag a block to move it. Select a block, then use Wider, Narrower, Taller or Shorter (one grid block at a time) to change its length and width. A floor or area can be removed only when it has no tables. New tables are placed automatically; add them below.</p>
        @endif
        <div class="plan-wrap">
            <div id="plan" class="plan @if ($editing) editing @endif" @unless ($editing) data-states="{{ route('staff.tables.states', $counter->branch) }}" @endunless data-cols="{{ $cols }}" data-rows="{{ $rows }}">
                @foreach ($planItems as $item)
                    <div class="pl pl-{{ $item->kind }} pl-x{{ $item->x }} pl-y{{ $item->y }} pl-w{{ $item->w }} pl-h{{ $item->h }}" data-kind="{{ $item->kind }}" data-label="{{ $item->label }}" data-x="{{ $item->x }}" data-y="{{ $item->y }}" data-w="{{ $item->w }}" data-h="{{ $item->h }}">@if ($item->kind === 'door'){{ $item->label ?: 'Door' }}@elseif ($item->kind === 'counter'){{ $item->label ?: 'Bar counter' }}@endif</div>
                @endforeach
                @foreach ($planTables as $t)
                    @php($state = ! $t->is_active ? 'off' : ($waiting->has($t->id) ? 'req' : ($visits->has($t->id) ? 'busy' : '')))
                    @php($classes = 'pl pl-table '.($t->shape === 'round' ? 'round ' : '').$state.' pl-x'.$t->plan_x.' pl-y'.$t->plan_y.' pl-w'.$t->plan_w.' pl-h'.$t->plan_h)
                    @if ($editing)
                        <div class="{{ $classes }}" data-kind="table" data-id="{{ $t->id }}" data-code="{{ $t->code }}" data-seats="{{ $t->capacity }}" data-shape="{{ $t->shape }}" data-t="{{ \App\Domain\Tables\Plan::sides($t)['top'] }}" data-r="{{ \App\Domain\Tables\Plan::sides($t)['right'] }}" data-b="{{ \App\Domain\Tables\Plan::sides($t)['bottom'] }}" data-l="{{ \App\Domain\Tables\Plan::sides($t)['left'] }}" data-x="{{ $t->plan_x }}" data-y="{{ $t->plan_y }}" data-w="{{ $t->plan_w }}" data-h="{{ $t->plan_h }}">
                            @include('tables.plan-table')
                        </div>
                    @else
                        <a href="#table-{{ $t->id }}" class="{{ $classes }}" data-kind="table">
                            @include('tables.plan-table')
                        </a>
                    @endif
                @endforeach
            </div>
            <div class="plan-legend"><span><i class="pl-table"></i>Free</span><span><i class="pl-table busy"></i>Busy</span><span><i class="pl-table req"></i>Guest request waiting</span><span><i class="pl-table off"></i>Inactive</span></div>
        </div>
        @if ($editing)
            <div class="plan-tools" id="plan-tools" data-save="{{ route('staff.tables.layout', [$counter->branch, $area->id]) }}">
                <button type="button" data-add="wall">+ Wall</button><button type="button" data-add="door">+ Door</button><button type="button" data-add="counter">+ Bar counter</button>
                <button type="button" id="plan-rotate" disabled>Rotate</button><button type="button" id="plan-wider" disabled>Wider +</button><button type="button" id="plan-narrower" disabled>Narrower −</button><button type="button" id="plan-taller" disabled>Taller +</button><button type="button" id="plan-shorter" disabled>Shorter −</button><button type="button" id="plan-delete" disabled>Delete block</button>
                <form method="POST" action="{{ route('staff.tables.layout', [$counter->branch, $area->id]) }}" id="plan-form">@csrf<input type="hidden" name="edit" value="1"><input type="hidden" name="layout" id="plan-layout"><button type="submit">Save layout</button></form>
            </div>
            <p id="plan-note" role="status"></p>
            <form method="POST" action="{{ route('staff.tables.save', $counter->branch) }}" id="plan-table-form" hidden>
                @csrf
                <input type="hidden" name="id" id="pt-id"><input type="hidden" name="area_id" value="{{ $area->id }}"><input type="hidden" name="edit" value="1">
                <strong>Selected table</strong>
                <label>Name <input name="code" id="pt-code" maxlength="20" required></label>
                <label>Seats <input type="number" name="capacity" id="pt-seats" min="1" max="50" required></label>
                <label>Shape <select name="shape" id="pt-shape"><option value="square">Square / rectangle</option><option value="round">Round</option></select></label>
                <button type="submit">Save table</button>
                <small>Saving a table reloads the page; save the layout first if you moved blocks.</small>
            </form>
            <p>Drag a seat dot toward another side of the table to change where the chairs are. Then press Save layout.</p>
        @endif
    @endif
    @if ($unplaced->isNotEmpty())
        <p>Not on a plan yet: {{ $unplaced->pluck('code')->implode(', ') }}. @if ($manage) Open “Edit plan” once to place them. @endif</p>
    @endif
</section>
@if ($editing)<script src="{{ asset('floor-plan.js') }}?v={{ @filemtime(public_path('floor-plan.js')) }}" defer></script>@endif
