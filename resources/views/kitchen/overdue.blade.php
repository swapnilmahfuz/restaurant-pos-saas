@if ($overdue > 0)
    <p class="overdue-banner" role="alert">
        <strong>{{ $overdue }} {{ \Illuminate\Support\Str::plural('order', $overdue) }} waiting more than {{ \App\Domain\Kitchen\Tickets::OVERDUE_MINUTES }} minutes</strong> and not ready yet.
        @if ($link)<a href="{{ route('staff.kitchen.index', $counter->branch) }}">Open Active orders</a>@endif
    </p>
@endif
