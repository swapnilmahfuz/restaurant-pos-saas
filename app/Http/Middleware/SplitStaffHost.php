<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * When STAFF_HOST is set, staff sign-in and staff pages live on that host and the company page on the main host.
 * Guest QR pages, receipts, registration and central stay on the main host and are untouched.
 */
class SplitStaffHost
{
    public function handle(Request $request, Closure $next): Response
    {
        $staffHost = strtolower(trim((string) config('landing.staff_host')));

        if ($staffHost === '' || ! $request->isMethodSafe()) {
            return $next($request);
        }

        $host = strtolower($request->getHost());
        $isStaffPath = $request->is('staff', 'staff/*');

        if ($host !== $staffHost && $isStaffPath) {
            return redirect()->away($request->getScheme().'://'.$staffHost.$request->getRequestUri(), 301);
        }

        if ($host === $staffHost && $request->is('/')) {
            return redirect()->away($request->getScheme().'://'.$staffHost.'/staff/login', 302);
        }

        return $next($request);
    }
}
