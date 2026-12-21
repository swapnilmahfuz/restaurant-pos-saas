<?php

use App\Http\Middleware\BrowserResponseHeaders;
use App\Http\Middleware\HideCentralFromGuests;
use App\Http\Middleware\RequireActiveAccount;
use App\Http\Middleware\RequireSalaryUnlock;
use App\Http\Middleware\SplitStaffHost;
use App\Http\Middleware\TodayOnReload;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(prepend: [SplitStaffHost::class, BrowserResponseHeaders::class]);
        $middleware->preventRequestForgery(except: ['hooks/*']);   // signed machine callbacks carry an HMAC, not a browser token
        $middleware->alias(['active' => RequireActiveAccount::class, 'today' => TodayOnReload::class, 'salary' => RequireSalaryUnlock::class]);
        $middleware->prependToPriorityList(SubstituteBindings::class, RequireActiveAccount::class);
        $middleware->prependToPriorityList(RequireActiveAccount::class, HideCentralFromGuests::class);
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('my/*') ? route('shop.signin') : route('staff.login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
