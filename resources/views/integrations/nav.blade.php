<nav class="pos-nav" aria-label="Operations">
    <a href="{{ route('staff.branches.show', $counter->branch) }}">{{ $counter->branch->name }}</a>
    <a href="{{ route('staff.integrations.index', $counter->branch) }}">Connections</a>
    <a href="{{ route('staff.integrations.consolidated', $counter->branch) }}">All branches</a>
</nav>
@if (session('status'))<p role="status">{{ session('status') }}</p>@endif
@if ($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
@if (session('secret'))<p role="alert">Signing secret (shown once, copy it now): <code>{{ session('secret') }}</code></p>@endif
