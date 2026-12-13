@php($r = $reservation ?? null)
<label>Guest name <input name="name" value="{{ old('name', $r?->name) }}" maxlength="80" required></label>
<label>Phone <input name="phone" value="{{ old('phone', $r?->phone) }}" maxlength="25" autocomplete="off"></label>
<label>Party size <input type="number" name="party_size" min="1" max="500" value="{{ old('party_size', $r?->party_size ?? 2) }}" required></label>
<label>Date <input type="date" name="date" value="{{ old('date', $r ? substr($r->starts_at, 0, 10) : ($date ?? '')) }}" required></label>
<label>Time <input type="time" name="time" value="{{ old('time', $r ? substr($r->starts_at, 11, 5) : '19:00') }}" required></label>
<label>Table
    <select name="table_id" required>
        @foreach ($tables as $option)
            <option value="{{ $option->id }}" @selected((int) old('table_id', $r?->table_id) === (int) $option->id)>{{ $option->code }} (seats {{ $option->capacity }})</option>
        @endforeach
    </select>
</label>
<label>Notes <input name="notes" value="{{ old('notes', $r?->notes) }}" maxlength="250"></label>
@if ($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
