@if (session('status'))<p role="status">{{ session('status') }}</p>@endif
@if ($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
@if ($counter->staff->restaurant->tenant_type !== 'production')
    <p class="sandbox" role="status">Sandbox · Purchasing data here is test data.</p>
@endif
