<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>StoneBox · Restaurant POS &amp; ERP</title>
<link rel="stylesheet" href="{{ asset('landing.css') }}?v={{ @filemtime(public_path('landing.css')) }}">
</head><body>
<header><div class="wrap"><a class="logo" href="#"><i>S</i>StoneBox</a>
<nav><a href="#features">Features</a><a href="#how">How it works</a><a href="#clients">Clients</a>@if ($phone)<a class="call" href="tel:{{ preg_replace('/[^0-9+]/', '', $phone) }}">📞 {{ $phone }}</a>@endif<a class="btn" href="{{ route('registration.form') }}">Enroll now</a></nav></div></header>

<div class="hero"><div class="wrap">
<div><span class="eyebrow">Restaurant POS + ERP</span>
<h1>Sell faster. Waste less. <em>Know your profit</em> every day.</h1>
<p>One easy system for your counter, kitchen, stock, staff and reports — for one branch or many. Works in any browser, no installation.</p>
<div class="cta"><a href="{{ route('registration.form') }}" class="btn w lg">Enroll your restaurant</a><a href="{{ route('demo.request') }}" class="btn ow lg">Get free demo</a></div>
@if ($phone)<p class="callline">Prefer to talk? <a href="tel:{{ preg_replace('/[^0-9+]/', '', $phone) }}"><b>Call now: {{ $phone }}</b></a> for a free demo or installation.</p>@endif
<div class="ticks"><span>Free demo</span><span>Set up for you</span><span>Bangla &amp; English support</span></div></div>
<div class="mock"><div class="bar"><b></b><b></b><b></b></div><div class="gr">
<div class="items"><div class="it"><i></i>Latte</div><div class="it"><i></i>Burger</div><div class="it"><i></i>Cappuccino</div><div class="it"><i></i>Pasta</div><div class="it"><i></i>Cake</div><div class="it"><i></i>Cold coffee</div></div>
<div class="ord"><b>Current order</b><div><span>2 × Latte</span><span>440</span></div><div><span>1 × Burger</span><span>320</span></div><div class="t"><span>Total</span><span>760</span></div><div class="pay">Pay · Cash</div></div></div></div>
</div></div>

<section class="cream"><div class="wrap c"><h2>See StoneBox in action</h2><p class="lead">A short message from our team. Video coming soon.</p>
<div class="vid"><div class="play"><svg viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg></div><span>Video message</span></div></div></section>

<section id="features"><div class="wrap c"><h2>One system. Everything covered.</h2><p class="lead">Start with the POS today. Switch on more modules as you grow.</p>
<div class="feat tl">
<div class="f"><div class="ic"><svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/></svg></div><h3>Fast POS billing</h3><p>Tap, bill, print. Cash, card and mobile payments.</p></div>
<div class="f"><div class="ic"><svg viewBox="0 0 24 24"><path d="M4 14h16a8 6 0 0 1-16 0ZM9 9c0-3 3-2 3-5M14 9c0-3 3-2 3-5"/></svg></div><h3>Kitchen &amp; QR tables</h3><p>Orders reach the kitchen live. Guests can order from a table QR.</p></div>
<div class="f"><div class="ic"><svg viewBox="0 0 24 24"><path d="M3 8l9-5 9 5v8l-9 5-9-5ZM3 8l9 5 9-5M12 13v8"/></svg></div><h3>Stock &amp; purchasing</h3><p>Recipes, ingredients and suppliers. Know your real food cost.</p></div>
<div class="f"><div class="ic"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3.5"/><path d="M2 20c0-4 3-6 7-6s7 2 7 6M17 5a3 3 0 0 1 0 6M19 14c2 1 3 3 3 6"/></svg></div><h3>Staff &amp; payroll</h3><p>Roles, attendance and salary. Each person sees only their work.</p></div>
<div class="f"><div class="ic"><svg viewBox="0 0 24 24"><path d="M3 21V3M3 21h18M7 16l4-5 3 3 6-8"/></svg></div><h3>Clear reports</h3><p>Top items, daily trend, payment mix, one-click Excel.</p></div>
<div class="f"><div class="ic"><svg viewBox="0 0 24 24"><rect x="3" y="6" width="18" height="14" rx="2"/><path d="M3 11h18M8 3v5M16 3v5"/></svg></div><h3>Many branches</h3><p>One owner login. Switch branches or see them combined.</p></div>
</div></div></section>

<section class="cream" id="how"><div class="wrap c"><h2>Live in 3 simple steps</h2><p class="lead">We do the heavy work. You start selling.</p>
<div class="steps"><div class="st"><h3>Enroll</h3><p>Tell us about your restaurant. Takes 2 minutes.</p></div><div class="st"><h3>We set it up</h3><p>Your menu, branches and staff, ready to use.</p></div><div class="st"><h3>Start selling</h3><p>Open the page, sign in, take your first order.</p></div></div></div></section>

<div class="stats"><div class="wrap"><div><b>Any device</b><span>phone, tablet, PC</span></div><div><b>No install</b><span>runs in the browser</span></div><div><b>Every branch</b><span>one owner view</span></div><div><b>Excel</b><span>reports in one click</span></div></div></div>

<section id="clients"><div class="wrap c"><h2>Restaurants growing with StoneBox</h2><p class="lead">Our clients</p>
<div class="clients tl">@foreach ($clients as $client)
<div class="cl"><i>{{ mb_strtoupper(mb_substr($client, 0, 1)) }}</i><div><b>{{ $client }}</b></div></div>
@endforeach
<div class="cl e">Your restaurant could be next →</div></div></div></section>

<section class="cream"><div class="wrap"><h2 class="c">Questions? Quick answers.</h2><p class="lead c">&nbsp;</p><div class="faq">
<details open><summary>Do I need to install anything?</summary><p>No. It runs in your browser on phone, tablet or computer.</p></details>
<details><summary>Can I try it before I enroll?</summary><p>Yes. Request a free demo and our team will call you and show you around.</p></details>
<details><summary>I have more than one branch. Is that OK?</summary><p>Yes. Each branch works separately and you can see them one by one or combined.</p></details>
<details><summary>Who can see my data?</summary><p>Only your own staff, each with the access of their role.</p></details></div></div></section>

<div class="final" id="enroll"><div class="wrap"><h2>Ready to grow your restaurant?</h2><p>Enroll today or see the free demo first. We will guide you.</p>
<div class="cta"><a href="{{ route('registration.form') }}" class="btn w lg">Enroll now</a><a href="{{ route('demo.request') }}" class="btn ow lg">Get free demo</a>@if ($phone)<a href="tel:{{ preg_replace('/[^0-9+]/', '', $phone) }}" class="btn ow lg">📞 Call now: {{ $phone }}</a>@endif</div></div></div>
<footer>© StoneBox Lab · <a href="{{ route('staff.login') }}">Restaurant staff sign in</a></footer>
<a href="{{ route('registration.form') }}" class="btn float">Enroll now</a>
</body></html>
