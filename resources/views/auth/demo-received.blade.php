@extends('layout')
@section('title', 'Thank you')
@section('content')
    <p>Thank you! We received your request and will call you soon.</p>
    <p><a href="{{ route('landing') }}">Back to home</a></p>
@endsection
