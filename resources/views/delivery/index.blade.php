@extends('layout')
@section('title', 'Home delivery')
@section('content')
    @php($money = \App\Domain\Pos\Money::display(...))
    @php($days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'])
    @php($zone = fn ($at) => \Illuminate\Support\Carbon::parse($at, 'UTC')->timezone('Asia/Dhaka')->format('d M, h:i A'))
    @if (session('status'))<p role="status" class="ao-flash">{{ session('status') }}</p>@endif
    @if ($errors->any())<div class="field-errors" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    <p class="ao-sub">Customers order from the public page; each request pops up here with a sound. Call the customer if you want to check, then Accept or Decline. Cash is taken by the rider; press Received payment when the money reaches you.</p>

    @php($sections = [
        'pending' => 'Waiting for your decision',
        'cooking' => 'Being cooked',
        'ready' => 'Ready – release to a rider',
        'way' => 'On the way – waiting for payment',
        'done' => 'Delivered and paid (last 24 hours)',
        'declined' => 'Declined (last 24 hours)',
    ])
    @foreach ($sections as $key => $label)
        @continue (empty($group[$key]) && ! in_array($key, ['pending', 'ready', 'way'], true))
        <section class="card dl-section">
            <h2>{{ $label }} <span class="home-badge">{{ count($group[$key]) }}</span></h2>
            @forelse ($group[$key] as $row)
                @php($items = $lines[$row->id] ?? collect())
                @php($total = (int) $items->sum(fn ($line) => $line->quantity * $line->unit_price_minor) + (int) $row->delivery_charge_minor)
                <article class="dl-row is-home">
                    <header>
                        <strong>{{ $row->name }}</strong>
                        <a href="tel:{{ $row->phone }}">{{ $row->phone }}</a>
                        <span class="muted">{{ $zone($row->created_at) }}</span>
                    </header>
                    <p>{{ $row->address }}</p>
                    @if ($row->note)<p class="muted">Note: {{ $row->note }}</p>@endif
                    <ul>
                        @foreach ($items as $line)<li>{{ $line->quantity }} × {{ $line->product_name }}</li>@endforeach
                        @if ($row->delivery_charge_minor > 0)<li>Delivery charge: {{ $money((int) $row->delivery_charge_minor) }}</li>@endif
                    </ul>
                    <p><strong>Total: {{ $money($total) }}</strong> · cash on delivery</p>
                    @if ($row->bill_id)<p><a href="{{ route('staff.pos.bill', [$counter->branch, $row->bill_id]) }}">Open bill</a></p>@endif
                    @if ($row->rider_name)<p>Rider: {{ $row->rider_name }} · <a href="tel:{{ $row->rider_phone }}">{{ $row->rider_phone }}</a></p>@endif
                    @if ($row->decision_reason)<p class="muted">Reason: {{ $row->decision_reason }}</p>@endif

                    @if ($key === 'pending')
                        <div class="dl-actions">
                            <form method="POST" action="{{ route('staff.delivery.accept', [$counter->branch, $row->id]) }}">@csrf <button class="guest-alert-accept">Accept</button></form>
                            <form method="POST" action="{{ route('staff.delivery.decline', [$counter->branch, $row->id]) }}">@csrf <input name="reason" maxlength="250" placeholder="Reason (optional)" aria-label="Reason for declining"> <button>Decline</button></form>
                        </div>
                    @elseif ($key === 'ready')
                        <form method="POST" action="{{ route('staff.delivery.release', [$counter->branch, $row->id]) }}" class="dl-actions">
                            @csrf
                            <label>Rider name <input name="rider_name" required maxlength="80"></label>
                            <label>Rider phone <input name="rider_phone" required maxlength="20" inputmode="tel"></label>
                            <button>Release for delivery</button>
                        </form>
                    @elseif ($key === 'way' && $canSettle)
                        <form method="POST" action="{{ route('staff.delivery.receive', [$counter->branch, $row->id]) }}" class="dl-actions">
                            @csrf
                            <label>Payment mode
                                <select name="method">@foreach ($counter->methods() as $method)<option value="{{ $method }}">{{ \App\Domain\Pos\Counter::METHODS[$method] ?? $method }}</option>@endforeach</select>
                            </label>
                            <label>Reference (needed for non-cash) <input name="reference" maxlength="120"></label>
                            <label class="dl-confirm"><input type="checkbox" name="confirmed" value="1" required> I received {{ $money($total) }}</label>
                            <button>Received payment</button>
                        </form>
                    @endif
                </article>
            @empty
                <p class="muted">Nothing here.</p>
            @endforelse
        </section>
    @endforeach

    @if ($counter->can('delivery.manage'))
        <section class="card dl-section" id="settings">
            <h2>Settings</h2>
            <p>Public order link: @if ($url)<strong>{{ $url }}</strong> @else not set yet @endif · now <strong>{{ $accepting ? 'taking orders' : 'closed to customers' }}</strong> (the switch above must be ON, and it is the opening hours that decide the rest: orders start 30 minutes after opening and stop 30 minutes before closing).</p>
            <form method="POST" action="{{ route('staff.delivery.settings', $counter->branch) }}" class="dl-settings" enctype="multipart/form-data">
                @csrf
                <label>Link name <input name="slug" value="{{ old('slug', $counter->branch->delivery_slug) }}" required maxlength="60" pattern="[a-z0-9]+(-[a-z0-9]+)*" autocomplete="off"></label>
                <label>Delivery charge (Tk, fixed) <input name="charge" inputmode="decimal" value="{{ old('charge', $money((int) $counter->branch->delivery_charge_minor)) }}" required></label>
                <label>Cuisine line shown under the name (for example Cafe · Burgers · Coffee) <input name="cuisine" maxlength="80" value="{{ old('cuisine', $counter->branch->delivery_cuisine) }}"></label>
                <label>Cover photo (JPG, PNG or WebP, up to 3 MB; a placeholder is shown without it) <input type="file" name="cover" accept="image/jpeg,image/png,image/webp"></label>
                @if ($counter->branch->delivery_cover_path)<label class="dl-confirm"><input type="checkbox" name="remove_cover" value="1"> Remove the current cover photo</label>@endif
                <p class="muted">The logo is the one set in Receipt and bill layout. Food photos are added on each food item.</p>
                <label class="dl-confirm"><input type="checkbox" name="marketplace_listed" value="1" @checked(old('marketplace_listed', $counter->branch->marketplace_listed))> Show this restaurant in the marketplace and in "Explore other restaurants" @if ($counter->branch->marketplace_blocked)<strong>(currently blocked by the platform)</strong>@endif</label>
                <fieldset>
                    <legend>Opening hours (Bangladesh time)</legend>
                    @foreach ($days as $i => $name)
                        @php($row = $hours[$i] ?? null)
                        <div class="dl-day">
                            <label><input type="checkbox" name="hours[{{ $i }}][is_open]" value="1" @checked($row?->is_open)> {{ $name }}</label>
                            <input type="time" name="hours[{{ $i }}][opens_at]" value="{{ $row?->is_open ? $row->opens_at : '10:00' }}" aria-label="{{ $name }} opens">
                            <input type="time" name="hours[{{ $i }}][closes_at]" value="{{ $row?->is_open ? $row->closes_at : '22:00' }}" aria-label="{{ $name }} closes">
                        </div>
                    @endforeach
                </fieldset>
                <button>Save settings</button>
            </form>
        </section>
    @endif
@endsection
