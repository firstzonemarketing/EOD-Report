<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RateLimiter::for('portal', fn (Request $request) => Limit::perMinute(150)->by($request->user()?->id ?? $request->ip()));
        RateLimiter::for('portal-login', function (Request $request) {
            $identity = $request->input('username', $request->input('email'));
            return [
            Limit::perMinute(20)->by('ip:'.$request->ip()),
                Limit::perMinutes(10, 8)->by('login:'.hash('sha256', strtolower(is_string($identity) ? $identity : ''))),
            ];
        });
    }
}
