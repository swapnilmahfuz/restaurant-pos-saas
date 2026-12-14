@extends('layout')
@section('title', 'Service keys')
@section('content')
    <p><a href="{{ route('central.home') }}">Central administration</a></p>
    @if (session('status'))<p role="status">{{ session('status') }}</p>@endif
    <p>Keys for outside services. They are stored encrypted and are never shown again after saving; type a new one to replace it.</p>
    @foreach ($slots as $slot => $info)
        <form method="POST" action="{{ route('central.settings.update', $slot) }}" class="record" autocomplete="off">
            @csrf
            @method('PUT')
            <label>{{ $info['label'] }} <input type="password" name="value" maxlength="500" autocomplete="new-password" placeholder="{{ $info['updated_at'] ? 'A key is saved' : 'Not set' }}"></label>
            <button type="submit">Save</button>
            @if ($info['updated_at'])
                <button type="submit" name="clear" value="1" formnovalidate>Remove</button>
                <small>Last changed {{ $info['updated_at'] }}</small>
            @endif
        </form>
    @endforeach
@endsection
