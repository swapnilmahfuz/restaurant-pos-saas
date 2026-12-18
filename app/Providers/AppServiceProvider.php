<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RateLimiter::for('registration', fn (Request $request) => [
            Limit::perHour(5)->by('registration:ip:'.$request->ip()),
            Limit::perHour(100)->by('registration:global'),
        ]);
        RateLimiter::for('public-demo', fn (Request $request) => [
            Limit::perHour(10)->by('demo:ip:'.$request->ip()),
            Limit::perHour(150)->by('demo:global'),
        ]);

        RateLimiter::for('guest-view', fn (Request $request) => Limit::perMinute(90)->by('guest-view:ip:'.$request->ip()));
        RateLimiter::for('guest-order', fn (Request $request) => [
            Limit::perMinute(10)->by('guest-order:table:'.hash('sha256', (string) $request->route('token')).':'.$request->ip()),
            Limit::perMinute(30)->by('guest-order:table:'.hash('sha256', (string) $request->route('token'))),
            Limit::perMinute(40)->by('guest-order:ip:'.$request->ip()),
        ]);

        RateLimiter::for('shop-view', fn (Request $request) => Limit::perMinute(90)->by('shop-view:ip:'.$request->ip()));
        RateLimiter::for('shop-signup', fn (Request $request) => [
            Limit::perHour(8)->by('shop-signup:ip:'.$request->ip()),
            Limit::perHour(200)->by('shop-signup:global'),
        ]);
        RateLimiter::for('shop-login', fn (Request $request) => [
            Limit::perMinute(20)->by('shop-login:ip:'.$request->ip()),
            Limit::perMinute(5)->by('shop-login:who:'.hash('sha256', is_scalar($request->input('phone')) ? preg_replace('/\D+/', '', (string) $request->input('phone')) : '')),
        ]);
        RateLimiter::for('shop-forgot', fn (Request $request) => [
            Limit::perHour(6)->by('shop-forgot:ip:'.$request->ip()),
            Limit::perHour(3)->by('shop-forgot:who:'.hash('sha256', is_scalar($request->input('phone')) ? preg_replace('/\D+/', '', (string) $request->input('phone')) : '')),
        ]);
        RateLimiter::for('shop-order', fn (Request $request) => [
            Limit::perMinute(6)->by('shop-order:ip:'.$request->ip()),
            Limit::perMinute(4)->by('shop-order:who:'.($request->user('customer')?->id ?? 'none')),
        ]);

        RateLimiter::for('demo-request', fn (Request $request) => [
            Limit::perHour(5)->by('demo-request:ip:'.$request->ip()),
            Limit::perHour(100)->by('demo-request:global'),
        ]);
        RateLimiter::for('profile-login', fn (Request $request) => [
            Limit::perMinute(30)->by('profile:ip:'.$request->ip()),
            Limit::perMinute(5)->by('profile:who:'.hash('sha256', $request->ip().'|'.(is_scalar($request->input('staff')) ? $request->input('staff') : ''))),
        ]);

        foreach (['staff'] as $guard) {
            RateLimiter::for($guard.'-login', function (Request $request) use ($guard): array {
                $identity = [$request->input('email')];
                $identity = array_map(
                    fn ($value) => is_string($value) ? Str::lower(trim(substr($value, 0, 254))) : '',
                    $identity,
                );
                $ip = $request->ip();

                return [
                    Limit::perMinute(30)->by($guard.':ip:'.$ip),
                    Limit::perMinute(5)->by($guard.':identity:'.hash('sha256', serialize([$ip, ...$identity]))),
                ];
            });
        }
    }
}
