@extends('layout')
@section('title', 'New sale')
@section('content')
    <div class="phone-lock-page" role="alert">
        <h2>Sales are not available on a phone</h2>
        <p>To take a sale, sign in on a tablet, computer or POS terminal.</p>
        <p><a class="button" href="{{ route('staff.home') }}">Back to workspace</a></p>
    </div>
@endsection
