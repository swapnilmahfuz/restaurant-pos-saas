@extends('layout')
@section('title', 'Menu and settings')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/cash.css') }}?v={{ @filemtime(public_path('css/cash.css')) }}">
@endpush
@section('content')
    @include('pos.navigation')
    @php($format = \App\Domain\Pos\Money::display(...))
    @if ($counter->staff->role === 'owner')
        <section id="settings">
            <h2>Branch billing settings</h2>
            <form method="POST" action="{{ route('staff.pos.settings', $counter->branch) }}">
                @csrf
                <input type="hidden" name="mode" value="pay_later">
                <label class="option"><input type="checkbox" name="mode" value="pay_first" @checked($counter->branch->pos_billing_mode === 'pay_first')> <strong>Pay first</strong> — the customer pays at the counter before the food is made and gets a token number</label>
                <p><small>Ticked: Pay First. The token is given to the customer with the receipt, shown on the kitchen and ready screens, and used to hand over the food. Unticked: Pay Later (table service); the customer pays at the end of the visit and the token field is not shown in the order window.</small></p>
                <label>Business day starts at (Asia/Dhaka)
                    <input type="time" name="cutoff" value="{{ $counter->branch->business_day_cutoff }}" required>
                </label>
                <p><small>Order numbers restart at 1 at this time each day.</small></p>
                <fieldset>
                    <legend>Enabled payment methods</legend>
                    @foreach (\App\Domain\Pos\Counter::METHODS as $code => $label)
                        <label class="option"><input name="methods[]" type="checkbox" value="{{ $code }}" @checked(in_array($code, $counter->methods(), true))> {{ $label }}</label>
                    @endforeach
                </fieldset>
                <label>Kitchen tickets
                    <select name="kitchen_output">
                        @foreach (['kds' => 'Kitchen display only', 'print' => 'Printed tickets only', 'both' => 'Display and printed tickets'] as $code => $label)
                            <option value="{{ $code }}" @selected($counter->branch->kitchen_output === $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Receipts
                    <select name="receipt_mode">
                        @foreach (['printed' => 'Printed only', 'digital' => 'Digital link only', 'hybrid' => 'Printed and digital'] as $code => $label)
                            <option value="{{ $code }}" @selected($counter->branch->receipt_mode === $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Thermal paper width
                    <select name="receipt_width">
                        <option value="80" @selected($counter->branch->receipt_width === 80)>80 mm</option>
                        <option value="58" @selected($counter->branch->receipt_width === 58)>58 mm</option>
                    </select>
                </label>
                <label>Reservation length (minutes) <input type="number" name="reservation_minutes" min="30" max="480" value="{{ $counter->branch->reservation_minutes }}"></label>
                <label>Stock consumption from recipes
                    <select name="inventory_trigger">
                        @foreach (\App\Domain\Inventory\Consumption::TRIGGERS as $code => $label)
                            <option value="{{ $code }}" @selected($counter->branch->inventory_trigger === $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <fieldset>
                    <legend>Cash checking</legend>
                    <input type="hidden" name="cash_settings" value="1">
                    <label class="option"><input type="checkbox" name="shifts_enabled" value="1" @checked($counter->branch->shifts_enabled)> Check cash shift by shift (otherwise one check for the whole business day)</label>
                    @php($rows = array_pad(array_values((array) $counter->branch->shifts), 4, ['name' => '', 'start' => '', 'end' => '']))
                    @for ($i = 0; $i < 4; $i++)
                        <div class="shift-row">
                            <label>Shift {{ $i + 1 }} name <input name="shift_name[]" maxlength="40" value="{{ old('shift_name.'.$i, $rows[$i]['name']) }}"></label>
                            <label>From <input type="time" name="shift_start[]" value="{{ old('shift_start.'.$i, $rows[$i]['start']) }}"></label>
                            <label>To <input type="time" name="shift_end[]" value="{{ old('shift_end.'.$i, $rows[$i]['end']) }}"></label>
                        </div>
                    @endfor
                    <p><small>Two to four shifts, in order, not overlapping, inside the business day. Sales and expenses are split by the time they were recorded. Leave unused rows empty.</small></p>
                    @error('shift_name')<p class="err" role="alert">{{ $message }}</p>@enderror
                    <label>Cash difference tolerance (৳) <input name="cash_tolerance" inputmode="decimal" maxlength="10" value="{{ number_format($counter->branch->cash_tolerance_minor / 100, 2, '.', '') }}"></label>
                    <p><small>A difference up to this amount shows as "Within tolerance" and needs no explanation.</small></p>
                </fieldset>
                <button>Save billing settings</button>
            </form>
        </section>
    @endif
    @if ($counter->staff->role === 'owner')
        <section id="layout">
            <h2>Receipt and bill layout</h2>
            <p><small>The logo is shared by all branches. The texts and the rounding apply to {{ $counter->branch->name }}.</small></p>
            <form method="POST" action="{{ route('staff.pos.layout', $counter->branch) }}" enctype="multipart/form-data">
                @csrf
                <label class="option"><input type="hidden" name="show_logo" value="0"><input type="checkbox" name="show_logo" value="1" @checked($counter->branch->receipt_show_logo)> Show the logo on receipts</label>
                @if ($logo)
                    <p><small>A logo is saved for this restaurant.</small></p>
                    <label class="option"><input type="checkbox" name="remove_logo" value="1"> Remove the current logo</label>
                @endif
                <label>Upload a logo (JPG, PNG or WebP, up to 3 MB) <input type="file" name="logo" accept="image/png,image/jpeg,image/webp"></label>
                <label>Header message (optional, under the restaurant name) <input name="receipt_header" maxlength="120" value="{{ $counter->branch->receipt_header }}"></label>
                <label>Footer message (optional) <input name="receipt_footer" maxlength="120" value="{{ $counter->branch->receipt_footer }}"></label>
                <label class="option"><input type="hidden" name="round_to_taka" value="0"><input type="checkbox" name="round_to_taka" value="1" @checked($counter->branch->round_to_taka)> Round each order total to the nearest whole taka (a Rounding line shows on the bill)</label>
                <button>Save receipt and bill layout</button>
            </form>
        </section>
        <section id="void-password">
            <h2>Void password</h2>
            @if ($voidProtected)
                <p><small>A void password is set. It is asked when an order is cancelled, a bill voided or money refunded. Saving a new one replaces it.</small></p>
            @else
                <p class="notice">No void password is set yet, so cancelling, voiding and refunding are only limited by who may do them. Set one to protect them.</p>
            @endif
            <form method="POST" action="{{ route('staff.pos.void-password', $counter->branch) }}">
                @csrf
                <label>Your own sign-in password <input type="password" name="current_password" autocomplete="current-password" required></label>
                <label>New void password (6 or more characters) <input type="password" name="void_password" autocomplete="new-password" minlength="6" required></label>
                <label>Type it again <input type="password" name="void_password_confirmation" autocomplete="new-password" minlength="6" required></label>
                <button>Save void password</button>
            </form>
        </section>
        <section id="access">
            <h2>Who may do what</h2>
            <p><small>Owners can always do everything. Applies to the whole restaurant.</small></p>
            <form method="POST" action="{{ route('staff.pos.permissions', $counter->branch) }}">
                @csrf
                @foreach (\App\Domain\Pos\Permissions::ROLES as $role)
                    <fieldset>
                        <legend>{{ ucfirst($role) }}</legend>
                        @foreach (\App\Domain\Pos\Permissions::ACTIONS as $code => $label)
                            <label class="option"><input type="checkbox" name="allow[{{ $role }}][]" value="{{ $code }}" @checked($permissions[$role][$code])> {{ $label }}</label>
                        @endforeach
                    </fieldset>
                @endforeach
                <button>Save permissions</button>
            </form>
        </section>
    @endif
    @if ($counter->staff->role === 'owner')
        <section id="taxes">
            <h2>Tax rates</h2>
            <p>VAT is worked out on the price plus service charge and SD. Tax is worked out before any discount. Rates are created for you when you type VAT, SD or service charge on a food item (Menu management → Food items). Edit their names or switch them off here.</p>
            @if (session('status'))<p role="status">{{ session('status') }}</p>@endif
            @foreach ($rates as $rate)
                <details>
                    <summary>{{ $rate->name }} · {{ \App\Domain\Pos\Tax::KINDS[$rate->kind] }} {{ rtrim(rtrim(number_format($rate->rate_bp / 100, 2), '0'), '.') }}% @unless ($rate->is_active) (inactive) @endunless</summary>
                    @include('pos.tax-form', ['rate' => $rate])
                </details>
            @endforeach
            <h3>Add a tax rate</h3>
            @include('pos.tax-form', ['rate' => null])
        </section>
    @endif
    <section id="categories">
        <h2>Categories</h2>
        <form method="POST" action="{{ route('staff.pos.categories', $counter->branch) }}">
            @csrf
            <label>Name <input name="name" required maxlength="120"></label>
            <input type="hidden" name="active" value="1">
            <button>Add category</button>
        </form>
        @foreach ($categories as $category)
            @if ($counter->staff->role === 'owner')
                <details>
                    <summary>{{ $category->name }} @unless ($category->active) (inactive) @endunless</summary>
                    <form method="POST" action="{{ route('staff.pos.categories', $counter->branch) }}">
                        @csrf
                        <input type="hidden" name="id" value="{{ $category->id }}">
                        <label>Name <input name="name" value="{{ $category->name }}" required maxlength="120"></label>
                        <label class="option"><input type="hidden" name="active" value="0"><input type="checkbox" name="active" value="1" @checked($category->active)> Active category</label>
                        <button>Save category</button>
                    </form>
                </details>
            @else
                <p>{{ $category->name }} @unless ($category->active) (inactive) @endunless</p>
            @endif
        @endforeach
    </section>
@endsection
