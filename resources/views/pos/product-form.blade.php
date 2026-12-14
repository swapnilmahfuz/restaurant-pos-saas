<form method="POST" action="{{ route('staff.pos.products', $counter->branch) }}">
    @csrf
    @if ($product)
        <input type="hidden" name="id" value="{{ $product->id }}">
    @endif
    <label>Product name <input name="name" value="{{ $product?->name }}" required maxlength="120"></label>
    <label>Description <textarea name="description" maxlength="500">{{ $product?->description }}</textarea></label>
    <label>Category
        <select name="category_id" required>
            @foreach ($categories as $category)
                <option value="{{ $category->id }}" @selected($product?->category_id === (int) $category->id)>{{ $category->name }}</option>
            @endforeach
        </select>
    </label>
    <label>Base selling price <input name="price" inputmode="decimal" value="{{ $product ? $format($product->price_minor) : '' }}" required maxlength="12"></label>
    @if ($counter->staff->role === 'owner' && ($rates ?? collect())->isNotEmpty())
        <fieldset>
            <legend>Taxes on this item</legend>
            @php($picked = collect($productTaxes[$product?->id] ?? [])->keyBy('tax_rate_id'))
            @foreach ($rates->where('is_active', true) as $rate)
                <label>{{ $rate->name }} ({{ \App\Domain\Pos\Tax::KINDS[$rate->kind] }} {{ rtrim(rtrim(number_format($rate->rate_bp / 100, 2), '0'), '.') }}%)
                    <select name="taxes[{{ $rate->id }}]">
                        <option value="">Not charged</option>
                        <option value="excl" @selected($picked->has($rate->id) && ! $picked[$rate->id]->inclusive)>Added on top of the price</option>
                        <option value="incl" @selected($picked->has($rate->id) && $picked[$rate->id]->inclusive)>Already inside the price</option>
                    </select>
                </label>
            @endforeach
        </fieldset>
    @endif
    <label class="option"><input type="hidden" name="active" value="0"><input type="checkbox" name="active" value="1" @checked($product?->active ?? true)> Active product</label>
    <button>{{ $product ? 'Save product' : 'Add product' }}</button>
</form>
