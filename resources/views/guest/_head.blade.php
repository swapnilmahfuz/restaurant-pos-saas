<header class="st-top">
    @if ($hasLogo)<img class="st-logo" src="{{ route('guest.logo', $token) }}" alt="" width="40" height="40">@else<span class="st-logo" aria-hidden="true">{{ mb_strtoupper(mb_substr(preg_replace('/[^\p{L}\p{N} ]/u', '', $table->restaurant_name), 0, 2)) }}</span>@endif
    <div class="st-name"><strong>{{ $table->restaurant_name }}</strong><small>{{ $table->branch_name }}</small></div>
    <span class="gu-table"><small>TABLE</small>{{ $table->code }}</span>
</header>
