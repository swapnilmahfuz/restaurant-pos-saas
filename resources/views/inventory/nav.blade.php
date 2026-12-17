@if (session('status'))<p role="status">{{ session('status') }}</p>@endif
@if ($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
@if ($counter->staff->restaurant->tenant_type !== 'production')
    <p class="sandbox" role="status">Sandbox · Stock and recipes here are test data.</p>
@endif
