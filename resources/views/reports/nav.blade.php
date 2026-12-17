@if (session('status'))<p role="status">{{ session('status') }}</p>@endif
@if ($counter->staff->restaurant->tenant_type !== 'production')
    <p class="sandbox" role="status">Sandbox · Only sandbox sales are shown.</p>
@endif
