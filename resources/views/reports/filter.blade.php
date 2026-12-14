<form method="GET" class="filters">
    @if ($all ?? false)<input type="hidden" name="all" value="1">@endif
    <label>Period
        <select name="range">
            @foreach (\App\Domain\Reports\Period::RANGES as $code => $name)
                <option value="{{ $code }}" @selected(($range ?? null) === $code)>{{ $name }}</option>
            @endforeach
            @if (($range ?? null) === null)<option value="" selected>Custom</option>@endif
        </select>
    </label>
    <button type="submit">Show</button>
</form>
<form method="GET" class="filters">
    @if ($all ?? false)<input type="hidden" name="all" value="1">@endif
    <label>From <input type="date" name="from" value="{{ $from }}" required></label>
    <label>To <input type="date" name="to" value="{{ $to }}" required></label>
    <button type="submit">Apply</button>
</form>
