@php($allowed = array_keys(array_filter($units, fn ($u) => $u[0] === $base)))
<select name="unit" aria-label="Unit">@foreach ($allowed as $code)<option value="{{ $code }}">{{ $code }}</option>@endforeach</select>
