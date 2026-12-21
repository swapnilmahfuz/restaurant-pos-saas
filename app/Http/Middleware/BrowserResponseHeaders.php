<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class BrowserResponseHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        // Public storefront pictures (not operational data) may be kept for a few minutes so a menu does not reload every photo.
        $response->headers->set('Cache-Control', $request->routeIs('shop.logo', 'shop.cover', 'shop.photo', 'guest.logo', 'guest.photo') ? 'public, max-age=300' : 'no-store, private');

        $scripts = $request->routeIs('staff.pos.counter', 'staff.pos.bill', 'staff.tables.index', 'staff.tables.requests', 'staff.kitchen.ticket', 'staff.pos.receipt', 'staff.reports.cash', 'staff.reports.daily', 'staff.reports.dashboard', 'staff.reports.pnl', 'staff.reports.expenses', 'central.restaurants.show', 'shop.show', 'guest.table') || $request->routeIs('staff.*') && $request->user('staff') ? "'self'" : "'none'";
        $response->headers->set('Content-Security-Policy', "default-src 'self'; script-src {$scripts}; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }
}
