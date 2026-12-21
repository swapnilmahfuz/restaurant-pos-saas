@extends('guest.layout')
@section('title', 'Review your order · Table '.$table->code)
@php($money = \App\Domain\Pos\Money::display(...))
@section('guesthead')@include('guest._head')@endsection
@section('content')
    <div class="gu-page">
        <h1 class="gu-h1">Your order</h1>
        <form method="POST" action="{{ route('guest.submit', $token) }}">
            @csrf
            <input type="hidden" name="key" value="{{ $key }}">
            <section class="gu-card">
                @foreach ($lines as $line)
                    <div class="gu-line">
                        <div class="gu-n"><b>{{ $line->name }}</b><small>Tk {{ $money((int) $line->price_minor) }} each{{ $line->note ? ' · '.$line->note : '' }}</small></div>
                        <label class="gu-q"><span class="sr-only">Quantity of {{ $line->name }}</span><input type="number" name="items[{{ $line->id }}][quantity]" min="0" max="20" value="{{ $line->quantity }}"></label>
                        <input type="hidden" name="items[{{ $line->id }}][note]" value="{{ $line->note }}">
                    </div>
                @endforeach
                <div class="gu-sum"><span>Estimated total</span><b>Tk {{ $money($total) }}</b></div>
                <small class="gu-hint">Set a quantity to 0 to remove an item. The staff confirm the final amount.</small>
            </section>
            <section class="gu-card"><h2>Note for the staff <small>(optional)</small></h2><label class="sr-only" for="gnote">Note</label><textarea id="gnote" name="note" rows="2" maxlength="250" placeholder="e.g. less spicy, serve together"></textarea></section>
            @if ($askCustomer)
                <section class="gu-card">
                    <h2>About you <small>(optional)</small></h2>
                    <p class="gu-hint">You do not have to give these to order. They are used only to recognise you on a later visit.</p>
                    <label>Name <input name="customer_name" maxlength="80" autocomplete="name"></label>
                    <label>Phone <input name="customer_phone" maxlength="25" inputmode="tel" autocomplete="tel"></label>
                    <label class="option"><input type="checkbox" name="marketing_consent" value="1"> {{ \App\Domain\Crm\Customers::consentText($table->restaurant_id) }}</label>
                </section>
            @endif
            <div class="gu-actions">
                <button type="submit" class="st-barbtn gu-place"><span>Place order</span><span>Tk {{ $money($total) }}</span></button>
                <a class="gu-back" href="{{ route('guest.table', $token) }}">← Add more food</a>
            </div>
        </form>
    </div>
@endsection
