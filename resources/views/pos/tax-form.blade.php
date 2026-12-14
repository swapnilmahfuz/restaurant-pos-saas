<form method="POST" action="{{ route('staff.pos.taxes', $counter->branch) }}">
    @csrf
    @if ($rate)<input type="hidden" name="id" value="{{ $rate->id }}">@endif
    <label>Name <input name="name" value="{{ $rate?->name }}" required maxlength="60"></label>
    <label>Kind
        <select name="kind">
            @foreach (\App\Domain\Pos\Tax::KINDS as $code => $label)
                <option value="{{ $code }}" @selected($rate?->kind === $code)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label>Rate (%) <input name="rate" inputmode="decimal" value="{{ $rate ? rtrim(rtrim(number_format($rate->rate_bp / 100, 2, '.', ''), '0'), '.') : '' }}" required maxlength="5"></label>
    <label class="option"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" @checked($rate?->is_active ?? true)> Active</label>
    <button>{{ $rate ? 'Save tax rate' : 'Add tax rate' }}</button>
</form>
