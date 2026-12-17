@if (session('status'))<p role="status">{{ session('status') }}</p>@endif
@if ($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
@if (session('secret'))<p role="alert">Signing secret (shown once, copy it now): <code>{{ session('secret') }}</code></p>@endif
