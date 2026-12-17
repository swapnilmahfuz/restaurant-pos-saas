@extends('layout')
@section('title', 'Food items')
@section('content')
    @include('pos.navigation')
    @php($format = \App\Domain\Pos\Money::display(...))
    @php($owner = $counter->staff->role === 'owner')
    @if (session('status'))<p role="status">{{ session('status') }}</p>@endif
    <section id="products">
        <div class="toolbar">
            <h2>All food items</h2>
            @if ($counter->staff->role === 'owner')@if ($categories->isNotEmpty())<a class="button" href="#add-product">+ Add food item</a> @endif<a class="button" href="{{ route('staff.pos.bulk', $counter->branch) }}">Bulk menu upload</a>@endif
        </div>
        @if ($categories->isEmpty())<p>Create a category first.</p>@endif
        <table>
            <thead><tr><th>Food item</th><th>Category</th><th>Price</th><th>Taxes</th><th>Status</th><th></th></tr></thead>
            <tbody>
                @forelse ($products as $product)
                    @php($option = $options->get($product->id))
                    @php($live = $option?->available && $product->active && $categories->get($product->category_id)?->active)
                    <tr>
                        <td><strong>{{ $product->name }}</strong>@if (! $product->photo_path) <span class="pill off">No photo yet</span>@endif</td>
                        <td>{{ $categories->get($product->category_id)?->name }}</td>
                        <td>{{ $format($option?->price_minor ?? $product->price_minor) }}</td>
                        <td>@forelse ($taxProfiles[$product->id] ?? [] as $kind => $tax)<small>{{ \App\Domain\Pos\Tax::KINDS[$kind] }} {{ rtrim(rtrim(number_format($tax['bp'] / 100, 2), '0'), '.') }}% {{ $tax['incl'] ? 'incl.' : 'excl.' }}</small><br>@empty<small>None</small>@endforelse</td>
                        <td><span class="pill {{ $live ? 'ok' : 'off' }}">{{ $live ? 'Available' : 'Unavailable' }}</span></td>
                        <td class="row-actions">
                            <a class="button small" href="#edit-p{{ $product->id }}">Edit</a>
                            @if ($counter->staff->role === 'owner')<a class="button small danger" href="#delete-p{{ $product->id }}">Delete</a>@endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6">No food items yet. Add your first one.</td></tr>
                @endforelse
            </tbody>
        </table>
        @include('pos.pages', ['pages' => $products])
    </section>

    @if ($counter->staff->role === 'owner' && $categories->isNotEmpty())
        <div class="modal" id="add-product">
            <a class="modal-backdrop" href="#" aria-label="Close"></a>
            <div class="modal-box" role="dialog" aria-label="Add food item">
                <div class="modal-head"><h2>Add food item</h2><a class="modal-close" href="#" aria-label="Close">×</a></div>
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
