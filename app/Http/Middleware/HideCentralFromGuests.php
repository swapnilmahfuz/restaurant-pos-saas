<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Anyone who is not signed in as a central administrator sees "not found" for every central address. */
class HideCentralFromGuests
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(Auth::guard('central')->check(), 404);

        return $next($request);
    }
}
