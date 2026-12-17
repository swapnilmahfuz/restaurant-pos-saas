@if (session('status'))
    <p role="status">{{ session('status') }}</p>
@endif
@if ($counter->staff->restaurant->tenant_type !== 'production')
    <p class="sandbox" role="status">Sandbox · Payments and refunds are simulated.</p>
@endif
<script src="{{ asset('tables.js') }}?v={{ @filemtime(public_path('tables.js')) }}" defer></script>
