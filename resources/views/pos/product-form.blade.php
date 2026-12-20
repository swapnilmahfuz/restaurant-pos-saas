<form method="POST" action="{{ route('staff.pos.products', $counter->branch) }}" class="item-form" enctype="multipart/form-data">
    @csrf
    @if ($product)
        <input type="hidden" name="id" value="{{ $product->id }}">
    @endif
    <label>Food item name <input name="name" value="{{ $product?->name }}" required maxlength="120"></label>
    <label>Category
        <select name="category_id">
            @if ($categories->isEmpty() || $product === null)<option value="">{{ $categories->isEmpty() ? 'Type a new category below' : 'Choose a category' }}</option>@endif
            @foreach ($categories as $category)
                <option value="{{ $category->id }}" @selected($product?->category_id === (int) $category->id)>{{ $category->name }}</option>
            @endforeach
        </select>
    </label>
    @if ($product === null)<label>Or a new category <input name="new_category" maxlength="120" placeholder="e.g. Desserts"></label>@endif
    <label>Selling price <input name="price" inputmode="decimal" value="{{ $product ? $format($product->price_minor) : '' }}" placeholder="0.00" required maxlength="12"></label>
    <label>Description (optional) <textarea name="description" maxlength="500">{{ $product?->description }}</textarea></label>
    <label>Photo (optional, JPG, PNG or WebP up to 3 MB) <input type="file" name="photo" accept="image/png,image/jpeg,image/webp"></label>
    @if ($product?->photo_path)
        <p><img class="item-photo" src="{{ route('staff.pos.photo', [$counter->branch, $product->id]) }}" alt="{{ $product->name }}" width="64" height="64"></p>
        <label class="option"><input type="checkbox" name="remove_photo" value="1"> Remove the photo</label>
    @endif
    @if ($counter->staff->role === 'owner')
        @php($profile = $taxProfiles[$product?->id] ?? [])
        <fieldset class="charges">
            <legend>Taxes and charges</legend>
            <p><small>Type the percentage and choose how it is charged. “Added on top” adds it to the price. “Already in the price” means the price you typed already includes it. Leave 0% for none.</small></p>
            @foreach (['vat' => 'VAT', 'sd' => 'SD', 'service' => 'Service / other'] as $kind => $label)
                @php($set = $profile[$kind] ?? null)
                <div class="charge-row">
                    <label>{{ $label }} %
                        <input name="{{ $kind }}_rate" inputmode="decimal" maxlength="5" value="{{ $set ? rtrim(rtrim(number_format($set['bp'] / 100, 2, '.', ''), '0'), '.') : '0' }}">
                    </label>
                    <label>How
                        <select name="{{ $kind }}_mode">
                            <option value="excl" @selected(! $set || ! $set['incl'])>Added on top of the price</option>
                            <option value="incl" @selected($set && $set['incl'])>Already in the price</option>
                            <option value="none">Not applicable</option>
                        </select>
                    </label>
                </div>
            @endforeach
        </fieldset>
    @endif
    <label class="option"><input type="hidden" name="active" value="0"><input type="checkbox" name="active" value="1" @checked($product?->active ?? true)> Active (shown on the menu)</label>
    <button>{{ $product ? 'Save food item' : 'Add food item' }}</button>
</form>
