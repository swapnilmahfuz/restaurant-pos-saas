@extends('layout')
@section('title', 'Menu and settings')
@section('content')
    @include('pos.navigation')
    @php($format = \App\Domain\Pos\Money::display(...))
    @if ($counter->staff->role === 'owner')
        <section id="settings">
            <h2>Branch billing settings</h2>
            <form method="POST" action="{{ route('staff.pos.settings', $counter->branch) }}">
                @csrf
                <label>Billing mode
                    <select name="mode">
                        <option value="pay_first" @selected($counter->branch->pos_billing_mode === 'pay_first')>Pay First</option>
                        <option value="pay_later" @selected($counter->branch->pos_billing_mode === 'pay_later')>Pay Later</option>
                    </select>
                </label>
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
                <label>Receipt footer (optional) <input name="receipt_footer" maxlength="120" value="{{ $counter->branch->receipt_footer }}"></label>
                <button>Save billing settings</button>
            </form>
        </section>
    @endif
    @if ($counter->staff->role === 'owner')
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
        <section>
            <h2>Taxes</h2>
            <p>VAT is worked out on the price plus service charge and SD. Tax is worked out before any discount. Pick the rates for each item under Products.</p>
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
    <section>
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
    <section id="products">
        <div class="toolbar">
            <h2>Products</h2>
            @if ($counter->staff->role === 'owner' && $categories->isNotEmpty())<a class="button" href="#add-product">+ Add product</a>@endif
        </div>
        @if ($categories->isEmpty())<p>Create a category first.</p>@endif
        <table>
            <thead><tr><th>Product</th><th>Category</th><th>Price</th><th>Status</th><th></th></tr></thead>
            <tbody>
                @forelse ($products as $product)
                    @php($option = $options->get($product->id))
                    @php($live = $option?->available && $product->active && $categories->get($product->category_id)?->active)
                    <tr>
                        <td><strong>{{ $product->name }}</strong></td>
                        <td>{{ $categories->get($product->category_id)?->name }}</td>
                        <td>{{ $format($option?->price_minor ?? $product->price_minor) }}</td>
                        <td><span class="pill {{ $live ? 'ok' : 'off' }}">{{ $live ? 'Available' : 'Unavailable' }}</span></td>
                        <td class="row-actions">
                            <a class="button small" href="#edit-p{{ $product->id }}">Edit</a>
                            @if ($counter->staff->role === 'owner')<a class="button small danger" href="#delete-p{{ $product->id }}">Delete</a>@endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5">No menu products yet.</td></tr>
                @endforelse
            </tbody>
        </table>
        @include('pos.pages', ['pages' => $products])
    </section>

    @if ($counter->staff->role === 'owner' && $categories->isNotEmpty())
        <div class="modal" id="add-product">
            <a class="modal-backdrop" href="#" aria-label="Close"></a>
            <div class="modal-box" role="dialog" aria-label="Add product">
                <div class="modal-head"><h2>Add product</h2><a class="modal-close" href="#" aria-label="Close">×</a></div>
                @include('pos.product-form', ['product' => null])
            </div>
        </div>
    @endif
    @foreach ($products as $product)
        @php($option = $options->get($product->id))
        <div class="modal" id="edit-p{{ $product->id }}">
            <a class="modal-backdrop" href="#" aria-label="Close"></a>
            <div class="modal-box" role="dialog" aria-label="Edit {{ $product->name }}">
                <div class="modal-head"><h2>Edit {{ $product->name }}</h2><a class="modal-close" href="#" aria-label="Close">×</a></div>
                @if ($counter->staff->role === 'owner')
                    <h3>Restaurant product</h3>
                    @include('pos.product-form', ['product' => $product])
                @endif
                <h3>Branch availability</h3>
                <form method="POST" action="{{ route('staff.pos.availability', $counter->branch) }}">
                    @csrf
                    <input type="hidden" name="product_id" value="{{ $product->id }}">
                    <label>Branch price (blank uses {{ $format($product->price_minor) }})
                        <input name="price" inputmode="decimal" value="{{ $option?->price_minor !== null ? $format($option->price_minor) : '' }}" maxlength="12">
                    </label>
                    <label class="option"><input type="hidden" name="available" value="0"><input type="checkbox" name="available" value="1" @checked($option?->available)> Available at this branch</label>
                    <button>Save branch availability</button>
                </form>
            </div>
        </div>
        @if ($counter->staff->role === 'owner')
            <div class="modal" id="delete-p{{ $product->id }}">
                <a class="modal-backdrop" href="#" aria-label="Close"></a>
                <div class="modal-box" role="dialog" aria-label="Delete {{ $product->name }}">
                    <div class="modal-head"><h2>Delete this item?</h2><a class="modal-close" href="#" aria-label="Close">×</a></div>
                    <p>“{{ $product->name }}” will be deleted and cannot be brought back. It leaves the menu at once. Old bills and reports that already used it keep its name, marked as a deleted item. A short note of who deleted it and when stays in the audit log.</p>
                    <form method="POST" action="{{ route('staff.pos.products.delete', [$counter->branch, $product->id]) }}">
                        @csrf
                        <div class="modal-actions"><a class="button" href="#">Cancel</a><button type="submit" class="danger">Delete for good</button></div>
                    </form>
                </div>
            </div>
        @endif
    @endforeach
@endsection
