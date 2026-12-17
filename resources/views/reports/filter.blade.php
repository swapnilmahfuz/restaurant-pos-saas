<form method="GET" class="rangebar" data-rangebar>
    @if ($all ?? false)<input type="hidden" name="all" value="1">@endif
    <label class="sr-only" for="range-select">Date range</label>
    <select name="range" id="range-select">
        @foreach (\App\Domain\Reports\Period::RANGES as $code => $name)
            <option value="{{ $code }}" @selected(($range ?? null) === $code)>{{ $name }}</option>
        @endforeach
        <option value="custom" @selected(($range ?? null) === null)>Custom dates</option>
    </select>
    <label class="sr-only" for="range-from">From</label>
    <input type="date" name="from" id="range-from" value="{{ $from }}" required>
    <label class="sr-only" for="range-to">To</label>
    <input type="date" name="to" id="range-to" value="{{ $to }}" required>
    <button type="submit">Apply</button>
</form>
<script src="{{ asset('range.js') }}?v={{ @filemtime(public_path('range.js')) }}" defer></script>
