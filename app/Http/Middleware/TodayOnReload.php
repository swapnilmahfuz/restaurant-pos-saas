<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A report opened for a past day or range shows that period only for the visit. Pressing reload (the browser asks the
 * server for a fresh copy) drops the chosen dates, so the page falls back to today by the server's Bangladesh date.
 */
class TodayOnReload
{
    private const PERIOD = ['range', 'from', 'to', 'date', 'month', 'shift'];

    public function handle(Request $request, Closure $next): Response
    {
        $control = strtolower((string) $request->headers->get('Cache-Control', '').' '.$request->headers->get('Pragma', ''));
        if ($request->isMethod('GET') && (str_contains($control, 'max-age=0') || str_contains($control, 'no-cache')) && $request->hasAny(self::PERIOD)) {
            return redirect($request->url().($request->except(self::PERIOD) ? '?'.http_build_query($request->except(self::PERIOD)) : ''));
        }

        return $next($request);
    }
}
